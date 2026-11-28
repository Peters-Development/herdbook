<?php

namespace App\Services\Inventory;

use App\Models\Domain;
use App\Models\Hostname;
use Closure;

/**
 * What a hostname may be: its name (a wildcard allowed, no scheme or path)
 * under its domain, and a redirect to another name. The hostname form
 * (HostnameForm) and the agent tools (WritesHostnames) validate against the
 * same rules, in the same words.
 */
final class HostnameRules
{
    public const int MAX_NAME = 253;

    public static function namePattern(): string
    {
        return '/^(\*\.)?'.Hostname::NAME_PATTERN.'$/i';
    }

    public static function nameMessage(): string
    {
        return __('Enter just the name, like app.example.com (no https:// or path).');
    }

    public static function redirectPattern(): string
    {
        return '/^'.Hostname::NAME_PATTERN.'$/i';
    }

    public static function redirectMessage(): string
    {
        return __('Enter just the name, like example.com (no https:// or path).');
    }

    /**
     * The name ends in its domain's.
     */
    public static function domainRule(?string $domainName): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($domainName): void {
            if ($domainName !== null && ! Hostname::belongsToDomain((string) $value, $domainName)) {
                $fail(__('The hostname must end in :domain.', ['domain' => $domainName]));
            }
        };
    }

    /**
     * A name doesn't redirect to itself.
     */
    public static function notItselfRule(mixed $fqdn): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($fqdn): void {
            if (mb_strtolower(trim((string) $value)) === mb_strtolower(trim((string) $fqdn))) {
                $fail(__('A name cannot redirect to itself.'));
            }
        };
    }

    /**
     * The domain a name belongs to: $current while it still does, else the
     * longest one in Herdbook it ends in (shop.eu.example.com under
     * eu.example.com rather than example.com).
     */
    public static function domainFor(string $fqdn, ?Domain $current = null): ?Domain
    {
        // Its own domain while the name still belongs to it: a person may
        // have put it under example.com while eu.example.com is there too.
        if ($current !== null && Hostname::belongsToDomain($fqdn, $current->name)) {
            return $current;
        }

        $fqdn = mb_strtolower(trim($fqdn));
        $labels = explode('.', ltrim($fqdn, '*.'));
        $candidates = [];

        // Every suffix: com, example.com, eu.example.com, ... (a local domain
        // can be a single label, such as "internal").
        for ($i = 0; $i < count($labels); $i++) {
            $candidates[] = implode('.', array_slice($labels, $i));
        }

        return Domain::query()
            ->whereIn('name', $candidates)
            ->get()
            ->filter(fn (Domain $domain): bool => Hostname::belongsToDomain($fqdn, $domain->name))
            ->sortByDesc(fn (Domain $domain): int => mb_strlen($domain->name))
            ->first();
    }
}
