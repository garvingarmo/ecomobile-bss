<?php

namespace App\Inventory;

enum SimStatus: string
{
    case InStock = 'in_stock';   // can be used
    case Reserved = 'reserved';  // held by an order in progress
    case Used = 'used';          // on a line
    case Check = 'check';        // the aggregator refused it, or the outcome is unclear: staff must look
    case Void = 'void';          // damaged, lost, returned to the aggregator
}
