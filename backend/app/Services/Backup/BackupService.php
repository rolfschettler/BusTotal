<?php

namespace App\Services\Backup;

use App\Exceptions\ConflictException;
use App\Models\AuditLog;
use App\Models\SuperadminAuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;
use ZipArchive;

/**
 * Sicherungen erstellen, auflisten, prüfen, hochladen und aufräumen (docs/DATENSICHERUNG.md), immer nur für die aktuelle Firma.
 *
 * Eine Sicherung ist eine ZIP-Datei im Sicherungsordner mit `manifest.json` und `database.jsonl`. Dokumente sind nie dabei,
 * sie liegen auf dem Server nur einmal (`DocumentStore`).
 */
class BackupService
{
    public const FORMAT = 1;

    public const TYPES = [
        'manuell' => 'Von Hand gesichert',
        'automatisch' => 'Automatisch gesichert in der Nacht',
        'deploy' => 'Automatisch gesichert vor einem Programm-Update',
        'vor-ruecksicherung' => 'Automatisch gesichert, bevor Daten wiederhergestellt wurden',
        'vor-aktualisierung' => 'Automatisch gesichert vor einem Datenbank-Update',
    ];

    public function __construct(
        private BackupScope $scope,
        private DatabaseExporter $exporter,
        private MigrationState $migrations,
        private BackupJournal $journal,
        private BackupSignature $signature,
        private BackupLock $lock,
    ) {}

    public function directory(): string
    {
        return $this->scope->directory();
    }

    /**
     * Erstellt eine Sicherung und gibt ihre Angaben zurück (wie in der Liste). Danach wird aufgeräumt.
     *
     * @param  ?Model  $user  wer sie ausgelöst hat
     * @param  ?string  $protect  Sicherung, die dabei nicht entfernt wird (sie wird gleich zurückgespielt)
     */
    public function create(string $type, ?Model $user = null, ?string $protect = null): array
    {
        if (! isset(self::TYPES[$type])) {
            throw new RuntimeException("Unbekannte Art der Sicherung: {$type}");
        }

        return $this->lock->run(fn () => $this->write($type, $user, $protect));
    }

    private function write(string $type, ?Model $user, ?string $protect): array
    {
        @set_time_limit(0);

        $dir = $this->directory();
        $work = $dir.'/.arbeit-'.Str::random(8);
        File::ensureDirectoryExists($work);
        $created = now();
        $name = $this->freeName($dir, $created);
        $part = $dir.'/'.$name.'.part';

        try {
            $counts = $this->exporter->export($work.'/database.jsonl');

            $zip = new ZipArchive;
            if ($zip->open($part, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Die Sicherungsdatei kann nicht angelegt werden.');
            }
            $zip->addFile($work.'/database.jsonl', 'database.jsonl');

            $manifest = [
                'format' => self::FORMAT,
                'scope' => $this->scope->id(),
                'created_at' => $created->toIso8601String(),
                'type' => $type,
                'created_by' => $user ? ['name' => $user->name, 'email' => $user->email] : null,
                'environment' => app()->environment(),
                'origin' => config('app.url'),
                'app_version' => SystemInfo::version(),
                'migrations' => $this->migrations->ran(),
                'counts' => $counts,
                'files' => ['database.jsonl' => hash_file('sha256', $work.'/database.jsonl')],
            ];
            $manifest['signature'] = $this->signature->sign($manifest);
            $zip->addFromString('manifest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            if (! $zip->close()) {
                throw new RuntimeException('Die Sicherungsdatei konnte nicht geschrieben werden.');
            }
            touch($part, $created->getTimestamp()); // danach richtet sich die Aufbewahrung
            File::move($part, $dir.'/'.$name);
        } catch (Throwable $e) {
            File::delete($part);
            throw $e;
        } finally {
            File::deleteDirectory($work);
        }

        $this->journal->write('erstellt', "{$name} (".self::TYPES[$type].')', $user);
        $this->audit('backup_created', ['file' => $name, 'type' => $type]);
        $this->prune($name, $protect);

        return $this->inspect($name);
    }

    /** Alle Sicherungen, neueste zuerst. Die Prüfsummen werden hier nicht geprüft (dauert bei großen Dateien). */
    public function list(): array
    {
        return collect(File::files($this->directory()))
            ->filter(fn ($f) => strtolower($f->getExtension()) === 'zip')
            ->map(fn ($f) => $this->inspect($f->getFilename()))
            ->sortByDesc(fn (array $b) => [$b['created_at'] ?? '', $b['name']])
            ->values()
            ->all();
    }

    /**
     * Angaben zu einer Sicherung. Mit $verify werden alle Prüfsummen nachgerechnet.
     *
     * status: ok (lesbar bzw. geprüft), damaged (beschädigt oder keine Sicherung), foreign (von einer anderen Firma oder einem
     * anderen Server), too_new (Programm zu alt)
     *
     * @param  bool  $anyOrigin  Herkunft nicht prüfen; nur für den Betreiber auf der Konsole
     */
    public function inspect(string $name, bool $verify = false, bool $anyOrigin = false): array
    {
        $path = $this->path($name);
        $info = [
            'name' => $name,
            'size' => filesize($path),
            'file_time' => Carbon::createFromTimestamp(filemtime($path))->toIso8601String(),
            'created_at' => null,
            'type' => null,
            'type_label' => null,
            'origin' => null,
            'environment' => null,
            'app_version' => null,
            'created_by' => null,
            'counts' => [],
            'unknown_migrations' => [],
            'pending_after_restore' => [],
            'verified' => false,
            'status' => 'damaged',
            'problem' => null,
        ];
        // Spätestens dann wird sie entfernt. Maßgeblich ist der Zeitpunkt der Datei, bei hochgeladenen also das Hochladen.
        $info['expires_at'] = Carbon::createFromTimestamp(filemtime($path))
            ->addDays((int) config('backup.max_age_days'))->toIso8601String();

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return [...$info, 'problem' => 'Die Datei ist keine lesbare ZIP-Datei.'];
        }

        try {
            $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
            if (! is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT || ! isset($manifest['files']['database.jsonl'])) {
                return [...$info, 'problem' => 'Die Datei ist keine Sicherung dieses Programms.'];
            }

            // Vor allem anderen: Angaben aus einer fremden Datei werden gar nicht erst angezeigt.
            if ($problem = $this->originProblem($manifest, $anyOrigin)) {
                return [...$info, 'status' => 'foreign', 'problem' => $problem];
            }

            $type = (string) ($manifest['type'] ?? '');
            $migrations = (array) ($manifest['migrations'] ?? []);
            $info = [
                ...$info,
                'created_at' => $manifest['created_at'] ?? null,
                'type' => $type,
                'type_label' => self::TYPES[$type] ?? $type,
                'origin' => $manifest['origin'] ?? null,
                'environment' => $manifest['environment'] ?? null,
                'app_version' => $manifest['app_version'] ?? null,
                'created_by' => $manifest['created_by'] ?? null,
                'counts' => (array) ($manifest['counts'] ?? []),
                'unknown_migrations' => $this->migrations->unknown($migrations),
                'pending_after_restore' => array_values(array_diff($this->migrations->known(), $migrations)),
                'status' => 'ok',
            ];

            if ($verify) {
                foreach ($manifest['files'] as $entry => $hash) {
                    if (! $this->entryMatches($zip, $entry, $hash)) {
                        return [...$info, 'status' => 'damaged', 'problem' => 'Die Sicherung ist beschädigt. Bitte eine andere Sicherung wählen.'];
                    }
                }
                $info['verified'] = true;
            }

            if ($info['unknown_migrations'] !== []) {
                $info['status'] = 'too_new';
                $info['problem'] = 'Die Sicherung ist neuer als das Programm. Erst muss der Betreiber das Programm aktualisieren, dann lässt sie sich wiederherstellen.';
            }

            return $info;
        } finally {
            $zip->close();
        }
    }

    /** Pfad einer Sicherung; nur einfache Dateinamen im Sicherungsordner der Firma sind erlaubt. */
    public function path(string $name): string
    {
        $path = $this->directory().'/'.$name;
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\.zip\z/', $name) || ! File::isFile($path)) {
            throw new NotFoundHttpException('Die Sicherung wurde nicht gefunden.');
        }

        return $path;
    }

    public function recordDownload(string $name, ?Model $user = null): void
    {
        $this->journal->write('heruntergeladen', $name, $user);
        $this->audit('backup_downloaded', ['file' => $name]);
    }

    /** Übernimmt eine hochgeladene Sicherung in den Sicherungsordner. Beschädigt oder von einer anderen Firma → 422. */
    public function storeUpload(UploadedFile $file, ?Model $user = null): array
    {
        $base = Str::of(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME))->ascii()
            ->replaceMatches('/[^A-Za-z0-9._-]+/', '-')->trim('-._')->limit(80, '')->value() ?: 'sicherung';
        $name = $base.'.zip';
        for ($i = 2; File::exists($this->directory().'/'.$name); $i++) {
            $name = "{$base}-{$i}.zip";
        }

        $file->move($this->directory(), $name);
        touch($this->directory().'/'.$name); // die Aufbewahrung zählt ab dem Hochladen
        $info = $this->inspect($name, verify: true);

        if (in_array($info['status'], ['damaged', 'foreign'], true)) {
            File::delete($this->directory().'/'.$name);
            $this->journal->write('abgelehnt', "{$name}: {$info['problem']}", $user);
            throw ValidationException::withMessages(['file' => [$info['problem']]]);
        }

        $this->journal->write('hochgeladen', $name, $user);
        $this->audit('backup_uploaded', ['file' => $name]);

        return $info;
    }

    /**
     * Behält je Art die letzten `backup.keep`, höchstens `backup.max_age_days` alt: Gelöschte Personendaten
     * sollen nicht unbegrenzt in Sicherungen bleiben. Es zählt der Zeitpunkt der Datei, damit eine
     * hochgeladene ältere Sicherung nicht gleich wieder verschwindet. Von Hand gelöscht wird nie.
     *
     * @param  ?string  ...$protect  Sicherungen, die auf jeden Fall bleiben
     * @return int Anzahl entfernter Sicherungen
     */
    public function prune(?string ...$protect): int
    {
        $all = collect($this->list())->sortByDesc('file_time');

        // Unlesbare und fremde Dateien haben keine Art: Für sie gilt nur das Höchstalter.
        $surplus = $all->whereNotNull('type')->groupBy('type')
            ->flatMap(fn (Collection $ofType) => $ofType->slice((int) config('backup.keep')));
        $expired = $all->filter(fn (array $b) => Carbon::parse($b['expires_at'])->isPast());

        $removed = $surplus->merge($expired)->pluck('name')->unique()->reject(fn (string $name) => in_array($name, $protect, true));
        $removed->each(function (string $name) {
            File::delete($this->directory().'/'.$name);
            $this->journal->write('aufgeräumt', $name);
        });

        return $removed->count();
    }

    /** Neueste Sicherung einer Art, z. B. für den Hinweis „letzte automatische Sicherung“. */
    public function latest(string $type): ?array
    {
        return collect($this->list())->firstWhere('type', $type);
    }

    public function assertRestorable(array $info): void
    {
        if ($info['status'] !== 'ok') {
            throw new ConflictException($info['problem'] ?? 'Die Sicherung kann nicht wiederhergestellt werden.');
        }
    }

    /** Gehört die Sicherung zu dieser Firma, und hat dieser Server sie geschrieben? */
    private function originProblem(array $manifest, bool $anyOrigin): ?string
    {
        $scope = (string) ($manifest['scope'] ?? '');
        if ($anyOrigin) {
            return ($scope === 'zentral') === $this->scope->isCentral() ? null
                : 'Die zentrale Datenbank und die Datenbank einer Firma lassen sich nicht vertauschen.';
        }
        if (! $this->signature->valid($manifest)) {
            return 'Diese Sicherung stammt nicht von diesem Server oder wurde verändert. Sie kann nicht wiederhergestellt werden.';
        }

        return $scope === $this->scope->id() ? null
            : 'Diese Sicherung gehört zu einer anderen Firma. Sie kann hier nicht wiederhergestellt werden.';
    }

    private function freeName(string $dir, Carbon $time): string
    {
        $base = 'sicherung-'.$this->scope->slug().'-'.$time->format('Ymd-His');
        $name = $base.'.zip';
        for ($i = 2; File::exists($dir.'/'.$name); $i++) {
            $name = "{$base}-{$i}.zip";
        }

        return $name;
    }

    private function entryMatches(ZipArchive $zip, string $entry, string $hash): bool
    {
        $stream = $zip->getStream($entry);
        if ($stream === false) {
            return false;
        }
        $ctx = hash_init('sha256');
        hash_update_stream($ctx, $stream);
        fclose($stream);

        return hash_equals($hash, hash_final($ctx));
    }

    private function audit(string $event, array $values): void
    {
        // Leere oder abgebrochen zurückgespielte Datenbank: Es gibt kein Protokoll (protokoll.log hat den Eintrag trotzdem).
        if ($this->scope->isCentral()) {
            Schema::hasTable('superadmin_audit_logs') && SuperadminAuditLog::record($event, null, null, $values);
        } elseif (Schema::hasTable('audit_logs')) {
            AuditLog::record($event, null, null, $values);
        }
    }
}
