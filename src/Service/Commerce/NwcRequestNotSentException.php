<?php

declare(strict_types=1);

namespace App\Service\Commerce;

/** No wallet request was published. All other failures must be treated as ambiguous. */
final class NwcRequestNotSentException extends NwcException {}
