<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Capture;

use Ruvelo\Device\Device;
use Throwable;

/**
 * Browser, system and kind of device, for an error's breakdowns: names and
 * major versions only. With ruvelo/laravel-device installed, its detection
 * is used; otherwise a few rules cover the browsers people use.
 *
 * @internal
 */
final class UserAgent
{
    /**
     * @return array{browser: string|null, os: string|null, device: string|null}
     */
    public static function describe(?string $userAgent): array
    {
        // Real agents are far shorter; a forged megabyte one is not read whole.
        $userAgent = substr(trim((string) $userAgent), 0, 512);

        if ($userAgent === '') {
            return ['browser' => null, 'os' => null, 'device' => null];
        }

        if (class_exists(Device::class)) {
            try {
                $device = Device::fromUserAgent($userAgent);

                return [
                    'browser' => $device->isBot ? ($device->botName ?? 'Bot') : self::named($device->browser->name, $device->browser->version),
                    'os' => self::named($device->os->name, $device->os->version),
                    'device' => $device->type->value === 'unknown' ? null : $device->type->value,
                ];
            } catch (Throwable) {
                // The rules below, then.
            }
        }

        return self::byRules($userAgent);
    }

    /**
     * Without ruvelo/laravel-device.
     *
     * @return array{browser: string|null, os: string|null, device: string|null}
     */
    public static function byRules(string $userAgent): array
    {
        return ['browser' => self::browser($userAgent), 'os' => self::os($userAgent), 'device' => self::device($userAgent)];
    }

    private static function browser(string $ua): ?string
    {
        if (preg_match('/bot\b|crawler|spider|curl\/|wget\/|python-requests|Go-http-client|HeadlessChrome/i', $ua) === 1) {
            return 'Bot';
        }

        foreach ([
            'Edge' => '/Edg(?:e|A|iOS)?\/(\d+)/',
            'Opera' => '/(?:OPR|Opera)\/(\d+)/',
            'Samsung Internet' => '/SamsungBrowser\/(\d+)/',
            'Firefox' => '/(?:Firefox|FxiOS)\/(\d+)/',
            'Chrome' => '/(?:Chrome|CriOS)\/(\d+)/',
            'Safari' => '/Version\/(\d+)(?:\.\d+)*.*Safari\//',
        ] as $name => $pattern) {
            if (preg_match($pattern, $ua, $match) === 1) {
                return $name.' '.$match[1];
            }
        }

        return null;
    }

    private static function os(string $ua): ?string
    {
        return match (true) {
            preg_match('/(?:iPhone|iPad|iPod).*? OS (\d+)/', $ua, $m) === 1 => 'iOS '.$m[1],
            preg_match('/Android (\d+)/', $ua, $m) === 1 => 'Android '.$m[1],
            preg_match('/Windows NT 10/', $ua) === 1 => 'Windows',
            preg_match('/Windows/', $ua) === 1 => 'Windows (older)',
            preg_match('/Mac OS X/', $ua) === 1 => 'macOS',
            preg_match('/CrOS/', $ua) === 1 => 'ChromeOS',
            preg_match('/Linux/', $ua) === 1 => 'Linux',
            default => null,
        };
    }

    private static function device(string $ua): string
    {
        return match (true) {
            preg_match('/bot\b|crawler|spider|curl\/|wget\//i', $ua) === 1 => 'bot',
            preg_match('/iPad|Tablet|Android(?!.*Mobile)/', $ua) === 1 => 'tablet',
            preg_match('/Mobile|iPhone|Android/', $ua) === 1 => 'phone',
            default => 'desktop',
        };
    }

    private static function named(?string $name, ?string $version): ?string
    {
        if ($name === null || $name === '') {
            return null;
        }

        $major = $version === null ? '' : (string) strtok($version, '.');

        return $major !== '' && $major !== '0' ? $name.' '.$major : $name;
    }
}
