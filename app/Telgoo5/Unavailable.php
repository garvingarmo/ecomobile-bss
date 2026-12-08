<?php

namespace App\Telgoo5;

/** Telgoo5 did not answer (no connection, timeout, server error, not logged in). */
class Unavailable extends \RuntimeException
{
}
