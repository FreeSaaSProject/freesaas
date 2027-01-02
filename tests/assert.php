<?php
declare(strict_types=1);

function unit_eq($got, $want, string $what = ''): void
{
    if ($got !== $want) {
        throw new RuntimeException(($what !== '' ? $what . ': ' : '') . 'got ' . var_export($got, true) . ', want ' . var_export($want, true));
    }
}

function unit_true($got, string $what = ''): void
{
    if ($got !== true) {
        throw new RuntimeException(($what !== '' ? $what . ': ' : '') . 'expected true, got ' . var_export($got, true));
    }
}
