<?php

declare(strict_types=1);

use App\BooksApiKernel;

$_SERVER['APP_RUNTIME_OPTIONS']['disable_dotenv'] = true;

require_once dirname(__DIR__, 2).'/vendor/autoload_runtime.php';

return static function (array $context): BooksApiKernel {
    return new BooksApiKernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
