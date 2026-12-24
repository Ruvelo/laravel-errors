<?php

declare(strict_types=1);

// A closure at file scope, as in routes/web.php: PHP 8.4 names it after this file's path.
return fn (): RuntimeException => new RuntimeException('From a routes file');
