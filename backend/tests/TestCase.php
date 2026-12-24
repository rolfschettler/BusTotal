<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\File;

abstract class TestCase extends BaseTestCase
{
    /** Eigener Sicherungsordner je Test, damit kein Test echte Sicherungen oder den Wartungsmodus einer Firma berührt. */
    protected function setUp(): void
    {
        parent::setUp();
        $dir = storage_path('framework/testing/backups-'.uniqid());
        config(['backup.path' => $dir]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($dir));
    }
}
