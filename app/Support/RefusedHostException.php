<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * PublicUrlGuard refused the host: a local-only or malformed name, or one that
 * resolves to a private or reserved address. A retry gets the same answer, so
 * this is a lasting configuration problem, unlike UnresolvableHostException.
 */
class RefusedHostException extends RuntimeException {}
