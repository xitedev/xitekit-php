<?php

declare(strict_types=1);

use Xite\Xitekit\Tests\Support\Spec;
use Xite\Xitekit\Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

/** A copy of a spec case in a temporary directory, changed by `$edit`. */
function editedCase(string $name, Closure $edit): string
{
    $dir = sys_get_temp_dir().'/xk-case-'.bin2hex(random_bytes(6));
    mkdir($dir);
    foreach (glob(Spec::dir().'/fixtures/access/'.$name.'/*') ?: [] as $file) {
        copy($file, $dir.'/'.basename($file));
    }
    $edit($dir);

    return $dir;
}

function editJson(string $path, Closure $edit): void
{
    $value = json_decode((string) file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
    $edit($value);
    file_put_contents($path, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}
