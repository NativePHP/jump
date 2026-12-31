<?php

namespace NativePHP\JumpClient\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static void connect(string $host, string|int $port)
 * @method static string|null capturePreview()
 * @method static string|null deviceModel()
 *
 * @see \NativePHP\JumpClient\JumpClient
 */
class JumpClient extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \NativePHP\JumpClient\JumpClient::class;
    }
}
