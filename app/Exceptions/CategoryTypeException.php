<?php

declare(strict_types=1);

namespace App\Exceptions;

use InvalidArgumentException;

final class CategoryTypeException extends InvalidArgumentException
{
    protected $message = 'The category type cannot be changed while it has transactions of another type.';
}
