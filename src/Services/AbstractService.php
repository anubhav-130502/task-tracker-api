<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Marker base for the service layer.
 *
 * Services hold business rules and orchestrate repositories. They must not be
 * aware of PSR-7 requests or responses - controllers translate HTTP into
 * plain arguments and services return plain data or models.
 */
abstract class AbstractService
{
}
