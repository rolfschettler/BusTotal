<?php

namespace App\Services\Backup;

use App\Enums\DocumentType;
use App\Exceptions\ConflictException;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Bestand der Dokumente einer Firma: archivierte Belege, E-Rechnungen und Logos (docs/DATENSICHERUNG.md, Abschnitt 3).
 *
 * Auf dem Server liegt jedes Dokument genau einmal. Die zweite Kopie liegt auf dem PC: Der Browser vergleicht seinen
 * Ordner mit `inventory()`, holt Fehlendes über `file()` und bringt nach einem Verlust Dateien über `putMissing()` zurück.
 * Dateien werden nie überschrieben und nie gelöscht, auch dann nicht, wenn kein Beleg mehr auf sie zeigt: Festgeschriebene
 * Belege sind aufzubewahren (GoBD).
 */
class DocumentStore
{
    /** Ordner in den Pfaden der Sicherung => Ordner im Speicher der Firma */
    private const FOLDERS = [
        'belege' => 'archive/documents',
        'e-rechnungen' => 'archive/einvoices',
        'logos' => 'logos',
    ];

    /** Ordner => Spalten der Tabelle documents */
    private const COLUMNS = [
        'belege' => ['archive_path', 'archive_sha256'],
        'e-rechnungen' => ['einvoice_path', 'einvoice_sha256'],
    ];

    private const NAME = '/^[A-Za-z0-9][A-Za-z0-9_-]*\.[a-z0-9]{2,5}\z/';

    private const LOGO = '/^logo-([0-9a-f]{64})\.(png|jpe?g|webp)\z/';

    public function __construct(private BackupJournal $journal) {}

    /**
     * Alle Dokumente laut Datenbank und alle Logos. Prüfsummen werden hier nicht nachgerechnet, sondern je Datei beim Abruf.
     *
     * @return list<array{path: string, size: int, sha256: string, name: string, missing: bool}> size 0: unbekannt, die Datei fehlt
     */
    public function inventory(): array
    {
        $items = [];
        foreach (self::COLUMNS as $folder => [$path, $sha]) {
            if (! $this->hasDocuments()) {
                break;
            }
            $existing = array_flip($this->names($folder));
            $rows = DB::table('documents')->whereNotNull($path)->orderBy('finalized_at')->orderBy('id')
                ->get(['type', 'number', "{$path} as path", "{$sha} as sha256"]);
            foreach ($rows as $row) {
                $name = basename($row->path);
                if ($row->path !== self::FOLDERS[$folder].'/'.$name || ! preg_match(self::NAME, $name)) {
                    continue;
                }
                $missing = ! isset($existing[$name]);
                $items[] = [
                    'path' => $folder.'/'.$name,
                    'size' => $missing ? 0 : (int) filesize($this->target($folder.'/'.$name)),
                    'sha256' => (string) $row->sha256,
                    'name' => trim((DocumentType::tryFrom($row->type)?->label() ?? 'Beleg').' '.$row->number)
                        .($folder === 'e-rechnungen' ? ' (E-Rechnung)' : ''),
                    'missing' => $missing,
                ];
            }
        }

        return [...$items, ...$this->logos()];
    }

    /** Zahlen für die Seite Datensicherung. */
    public function summary(): array
    {
        $items = collect($this->inventory());

        return [
            'count' => $items->count(),
            'size' => $items->sum('size'),
            'missing' => $items->where('missing', true)->count(),
            // Archivierte Belege, die der Stand der Datenbank nicht (mehr) kennt
            'without_entry' => $this->withoutEntry(),
        ];
    }

    /**
     * Vollständiger Pfad eines Dokuments aus dem Bestand, nach Prüfung der Prüfsumme.
     *
     * @throws ConflictException wenn die Datei fehlt oder verändert wurde
     */
    public function file(string $path): string
    {
        $sha = $this->find($path);
        $file = $this->target($path);
        if (! File::isFile($file)) {
            throw new ConflictException('Das Dokument fehlt auf dem Server.');
        }
        if (! hash_equals($sha, hash_file('sha256', $file))) {
            throw new ConflictException('Das Dokument auf dem Server ist beschädigt.');
        }

        return $file;
    }

    /**
     * Legt ein fehlendes Dokument wieder ab, aber nur, wenn es laut Datenbank dazugehört, fehlt und unverändert ist.
     *
     * @param  string  $source  Datei, deren Inhalt übernommen wird (bleibt liegen)
     *
     * @throws ConflictException wenn das Dokument schon da ist
     */
    public function putMissing(string $path, string $source): void
    {
        $sha = $this->find($path);
        $target = $this->target($path);
        if (File::exists($target)) {
            throw new ConflictException('Das Dokument ist auf dem Server schon vorhanden.');
        }
        if (! hash_equals($sha, hash_file('sha256', $source))) {
            throw ValidationException::withMessages(['file' => ['Die Datei auf dem PC wurde verändert und passt nicht zum Dokument.']]);
        }

        File::ensureDirectoryExists(dirname($target));
        $part = $target.'.'.Str::random(8).'.part';
        try {
            if (! File::copy($source, $part) || hash_file('sha256', $part) !== $sha) {
                throw new RuntimeException("Das Dokument {$path} konnte nicht abgelegt werden.");
            }
            File::move($part, $target);
        } finally {
            File::delete($part);
        }
    }

    /** Vermerkt eine vollständige Sicherung auf einen PC (Erinnerung auf der Startseite, übersteht eine Rücksicherung). */
    public function recordFullBackup(int $documents, int $missing, ?User $user): void
    {
        $this->journal->set('last_full_backup_at', now()->toIso8601String());
        $this->journal->write('auf-pc-gesichert', "{$documents} Dokumente".($missing ? ", {$missing} nicht verfügbar" : ''), $user);
        AuditLog::record('backup_saved_to_pc', null, null, ['documents' => $documents, 'missing' => $missing]);
    }

    private function withoutEntry(): int
    {
        if (! $this->hasDocuments()) {
            return 0;
        }
        $count = 0;
        foreach (self::COLUMNS as $folder => [$path]) {
            // Zuerst die Dateien, dann die Einträge: Was dazwischen festgeschrieben wird, gilt so nicht als überzählig.
            $names = preg_grep(self::NAME, $this->names($folder));
            $known = DB::table('documents')->whereNotNull($path)->pluck($path)->map(fn ($p) => basename($p))->flip();
            $count += count(array_filter($names, fn (string $name) => ! $known->has($name)));
        }

        return $count;
    }

    /** Logos stehen unter ihrem SHA-256; frühere bleiben erhalten und gehören mit zum Bestand. */
    private function logos(): array
    {
        $names = array_values(preg_grep(self::LOGO, $this->names('logos')));
        $items = array_map(fn (string $name) => [
            'path' => 'logos/'.$name,
            'size' => (int) filesize($this->target('logos/'.$name)),
            'sha256' => substr($name, 5, 64),
            'name' => 'Logo',
            'missing' => false,
        ], $names);

        $current = $this->currentLogo();
        if ($current !== null && ! in_array($current, $names, true)) {
            $items[] = ['path' => 'logos/'.$current, 'size' => 0, 'sha256' => substr($current, 5, 64), 'name' => 'Logo', 'missing' => true];
        }

        return $items;
    }

    private function currentLogo(): ?string
    {
        $path = Schema::hasTable('company_settings') ? DB::table('company_settings')->value('logo_path') : null;
        $name = basename((string) $path);

        return $path === 'logos/'.$name && preg_match(self::LOGO, $name) ? $name : null;
    }

    /** Prüfsumme eines Dokuments aus dem Bestand; alles andere → 404. Pfade kommen vom Browser und werden deshalb nie ungeprüft benutzt. */
    private function find(string $path): string
    {
        [$folder, $name] = [...explode('/', $path, 2), ''];

        if (isset(self::COLUMNS[$folder]) && preg_match(self::NAME, $name) && $this->hasDocuments()) {
            [$column, $sha] = self::COLUMNS[$folder];
            // Der Name beginnt mit der id des Belegs (DocumentArchive); die Pfadspalten haben keinen Index.
            $value = DB::table('documents')->where('id', substr($name, 0, 36))->where($column, self::FOLDERS[$folder].'/'.$name)->value($sha);
            if ($value) {
                return $value;
            }
        }
        if ($folder === 'logos' && preg_match(self::LOGO, $name, $m)
            && ($name === $this->currentLogo() || File::isFile($this->target($path)))) {
            return $m[1];
        }

        throw new NotFoundHttpException;
    }

    /** Vollständiger Pfad. Nur mit geprüften Pfaden aufrufen. */
    private function target(string $path): string
    {
        [$folder, $name] = explode('/', $path, 2);

        return $this->disk()->path(self::FOLDERS[$folder].'/'.$name);
    }

    /** @return list<string> Namen der Dateien in einem Ordner */
    private function names(string $folder): array
    {
        $dir = $this->disk()->path(self::FOLDERS[$folder]);

        return File::isDirectory($dir) ? array_values(array_diff(scandir($dir) ?: [], ['.', '..'])) : [];
    }

    /** Speicher der aktuellen Firma (der TenantManager stellt ihn je Firma um). */
    private function disk(): Filesystem
    {
        return Storage::disk('local');
    }

    /** Fehlt die Tabelle (abgebrochene Rücksicherung), bleibt die Seite Datensicherung benutzbar. */
    private function hasDocuments(): bool
    {
        return Schema::hasTable('documents');
    }
}
