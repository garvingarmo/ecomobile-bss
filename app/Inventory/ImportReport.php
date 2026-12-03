<?php

namespace App\Inventory;

/** What an import found (dry run) or did (applied). Line numbers are the file's own (header = line 1). */
final class ImportReport
{
    public int $rowsInFile = 0;

    /** @var array<string, array{code: ?string, sku: ?string, imsi: ?string, pin1: ?string, puk1: ?string, pin2: ?string, puk2: ?string}> ICCID => what is stored with it */
    public array $toAdd = [];

    /** @var list<int> */
    public array $invalid = [];

    /** @var list<int> */
    public array $missingCode = [];

    /** @var list<int> */
    public array $duplicateInFile = [];

    /** @var list<string> */
    public array $alreadyInInventory = [];

    public bool $applied = false;

    public ?int $batchId = null;

    /** @param  array<string, ?string>  $columns  the columns used */
    public function __construct(public readonly array $columns) {}
}
