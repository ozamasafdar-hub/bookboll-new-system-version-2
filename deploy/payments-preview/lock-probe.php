<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

chdir('/app');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (PHP_SAPI !== 'cli' || !config('preview.enabled') || !config('preview.workspace')
    || DB::getDatabaseName() !== 'bookboll_preview' || config('cache.default') !== 'database'
    || !DB::table('preview_import_marker')->exists()) {
    throw new RuntimeException('Lock check requires the isolated database-backed preview.');
}

// Use the same store and independent PHP processes as HTTP and the workers.
$id = $argv[1] ?? bin2hex(random_bytes(16));
if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new RuntimeException('Invalid lock probe.');
$name = 'release-lock-probe:'.$id;
$lock = Cache::lock($name, 60);
if (isset($argv[1])) {
    $acquired = $lock->get();
    if ($acquired && !$lock->release()) exit(1);
    exit($acquired === ($argv[2] === 'available') ? 0 : 1);
}

$probe = fn ($state) => (new Process([PHP_BINARY, __FILE__, $id, $state]))->setTimeout(20)->mustRun();
if (!$lock->get()) throw new RuntimeException('Could not acquire the preview test lock.');
try {
    $probe('held');
} finally {
    if (!$lock->release()) throw new RuntimeException('Could not release the preview test lock.');
}
$probe('available');
echo "Preview payment lock passed across PHP processes and released.\n";
