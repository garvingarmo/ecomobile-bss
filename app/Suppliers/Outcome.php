<?php

namespace App\Suppliers;

/**
 * How an aggregator call ended, in plain terms.
 *
 * Unknown means we do not know whether a state-changing call took effect (timeout, gateway failure):
 * never retry it blindly, look up the line's real state first.
 */
enum Outcome: string
{
    case Success = 'success';
    case Warning = 'warning';   // done, but the aggregator added a warning (e.g. GENS-0420)
    case Failed = 'failed';     // the aggregator refused it; nothing changed
    case Unknown = 'unknown';   // no clear answer
}
