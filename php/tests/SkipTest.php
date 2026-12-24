<?php
declare(strict_types=1);

namespace FmbTest;

use RuntimeException;

/** Thrown by a test that cannot run in this environment (reported as "skip", not "pass"). */
final class SkipTest extends RuntimeException
{
}
