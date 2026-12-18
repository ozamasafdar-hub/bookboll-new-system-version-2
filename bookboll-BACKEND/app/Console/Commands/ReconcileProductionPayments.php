<?php

namespace App\Console\Commands;

use App\Services\HistoricalReceiptPlan;
use App\Services\ProductionPaymentReconciliation;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

final class ReconcileProductionPayments extends Command
{
    protected $signature = 'payments:reconcile-history {action : plan, apply, verify or reverse}
        {input : Private cohort file for plan, saved plan otherwise}
        {--output= : New private plan file} {--authorization= : Detached operations approval}
        {--reversed : Verify the compensated state}';
    protected $description = 'Plan and audit closed historical receipt batches without moving money';

    public function handle(ProductionPaymentReconciliation $runner): int
    {
        try {
            $input = $this->read($this->argument('input'));
            $action = $this->argument('action');
            if ($action === 'plan') {
                $plan = $runner->plan($input);
                $path = $this->option('output');
                if (!$path || !is_dir(dirname($path)) || $this->publicPath(dirname($path))) {
                    throw new RuntimeException('Choose a private output directory');
                }
                $mask = umask(0077);
                try {
                    $stream = fopen($path, 'xb');
                    $json = HistoricalReceiptPlan::json($plan);
                    if (!$stream || fwrite($stream, $json) !== strlen($json) || !fflush($stream)) throw new RuntimeException('Write failed');
                    fclose($stream);
                } finally {
                    umask($mask);
                }
                $this->line(HistoricalReceiptPlan::json(['plan_sha256'=>$runner::digest($plan),'inventory'=>$plan['inventory'],
                    'operations'=>count($plan['operations']),'exceptions'=>count($plan['exceptions'])]));
                return $plan['exceptions'] ? self::FAILURE : self::SUCCESS;
            }
            $result = match ($action) {
                'verify' => $runner->verify($input, $this->option('reversed')),
                'apply' => $runner->apply($input, $this->read($this->option('authorization'))),
                'reverse' => $runner->reverse($input, $this->read($this->option('authorization'))),
                default => throw new RuntimeException('Unknown operation'),
            };
            $this->line(HistoricalReceiptPlan::json($result));
            return self::SUCCESS;
        } catch (Throwable $e) {
            // SQL and file exceptions can contain customer data. Never print them in release logs.
            $this->error(get_class($e) === RuntimeException::class ? $e->getMessage() : 'Reconciliation stopped. Check private inputs, schema and authorization.');
            return self::FAILURE;
        }
    }

    private function publicPath(string $path): bool
    {
        return !realpath($path) || str_starts_with(strtolower(realpath($path).DIRECTORY_SEPARATOR),
            strtolower(realpath(public_path()).DIRECTORY_SEPARATOR));
    }

    private function read(?string $path): array
    {
        if (!$path || !is_file($path) || $this->publicPath($path)) throw new RuntimeException('Private input required');
        return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }
}
