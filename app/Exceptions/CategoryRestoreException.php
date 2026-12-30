<?php

declare(strict_types=1);

namespace App\Exceptions;

use InvalidArgumentException;

final class CategoryRestoreException extends InvalidArgumentException
{
    protected $message = 'The category cannot be restored.';
}
