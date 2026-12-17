<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * PublicUrlGuard could not resolve the host: a DNS answer that may come back,
 * unlike a host the guard refuses.
 */
class UnresolvableHostException extends RuntimeException {}
