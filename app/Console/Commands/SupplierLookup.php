<?php

namespace App\Console\Commands;

use App\Suppliers\Suppliers;
use Illuminate\Console\Command;
use Throwable;

/**
 * READ-ONLY: asks an aggregator about a SIM or a line and prints the plain answer. Changes nothing anywhere.
 * Staff tool: a SIM answer includes its PUKs. To get a SIM's codes with an access record, use sim:codes.
 * Used to prove the connection on the server (IP, login, adapter) before anything is activated.
 */
class SupplierLookup extends Command
{
    protected $signature = 'supplier:lookup {supplier : pwg, 321, ...} {what : sim or line} {value : ICCID or phone number}';

    protected $description = 'READ-ONLY: look up a SIM or a line at an aggregator';

    public function handle(Suppliers $suppliers): int
    {
        $what = $this->argument('what');
        if (! in_array($what, ['sim', 'line'], true)) {
            $this->error('what: sim or line.');

            return self::FAILURE;
        }

        try {
            $supplier = $suppliers->get($this->argument('supplier'));
            $driver = config('suppliers.'.$this->argument('supplier').'.driver');
            $result = $what === 'sim' ? $supplier->querySim($this->argument('value')) : $supplier->lineInquiry($this->argument('value'));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line("Supplier {$supplier->code()} ({$driver}), {$what} lookup");
        $this->line('Outcome: '.$result->outcome->value.'   Our transaction ID: '.$result->transactionId);
        if ($result->errorCode !== null) {
            $this->warn("Error {$result->errorCode}: {$result->errorMessage}");
        }
        foreach ($result->warnings as $w) {
            $this->warn("Warning: {$w}");
        }
        foreach ($result->data as $key => $value) {
            $this->line(sprintf('  %-22s %s', $key, is_array($value) ? json_encode($value) : var_export($value, true)));
        }

        return $result->ok() ? self::SUCCESS : self::FAILURE;
    }
}
