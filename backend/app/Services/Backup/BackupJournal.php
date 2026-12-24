<?php

namespace App\Services\Backup;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;

/**
 * Eigenes Protokoll der Datensicherung (`protokoll.log`, nur anfügen) und kleiner Zustand (`zustand.json`), je Firma.
 * Beides liegt im Sicherungsordner und übersteht damit eine Rücksicherung.
 */
class BackupJournal
{
    public function __construct(private BackupScope $scope) {}

    public function write(string $event, string $text, ?Model $user = null): void
    {
        $who = $user ? "{$user->name} <{$user->email}>" : 'System';
        // Eine Zeile je Eintrag, auch wenn eine Fehlermeldung Umbrüche enthält
        $line = implode("\t", array_map(fn (string $v) => preg_replace('/\s+/', ' ', $v), [now()->format('Y-m-d H:i:s'), $event, $who, $text]));
        File::append($this->scope->directory().'/protokoll.log', $line."\n");
    }

    public function get(string $key): mixed
    {
        return $this->state()[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        File::put($this->file(), json_encode([...$this->state(), $key => $value], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    private function file(): string
    {
        return $this->scope->directory().'/zustand.json';
    }

    private function state(): array
    {
        return File::exists($this->file()) ? (json_decode(File::get($this->file()), true) ?: []) : [];
    }
}
