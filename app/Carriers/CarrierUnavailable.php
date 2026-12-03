<?php

namespace App\Carriers;

use RuntimeException;

/** Thrown when a request is refused at once (e.g. an activation while the carrier is down, if the caller asks so). */
final class CarrierUnavailable extends RuntimeException {}
