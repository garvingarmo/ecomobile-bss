<?php

namespace App\Lines;

use RuntimeException;

/** A line action that could not be done; the message is for staff. */
final class LineProblem extends RuntimeException {}
