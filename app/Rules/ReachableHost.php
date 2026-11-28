<?php

namespace App\Rules;

use App\Models\Check;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Not Herdbook's own host, its containers or a cloud's metadata service:
 * an agent can't make Herdbook's checks look at what only the host reaches
 * there, through a check's target or through what checks follow (a
 * server's address, a hostname's name). Refused: localhost, a name without
 * a dot (a container such as "app" or "vaultwarden"), an address in a form
 * other than the usual one (127.1, 2130706433, 0x7f.0.0.1), and a loopback,
 * unspecified or link-local address, also mapped into IPv6. A name that
 * resolves to one gets through: names are not resolved here.
 */
class ReachableHost implements ValidationRule
{
    /**
     * @param  string  $message  what the agent is told (translated)
     * @param  bool  $target  the value is a check's target (a URL, host:port): its host is checked
     */
    public function __construct(private readonly string $message, private readonly bool $target = false) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $host = $this->target ? Check::hostOf((string) $value) : (string) $value;

        if (! self::allows(mb_strtolower($host))) {
            $fail($this->message);
        }
    }

    public static function allows(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = (string) inet_pton($host);

            // ::ffff:127.0.0.1 and ::127.0.0.1 are IPv4 addresses.
            if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff") || (str_starts_with($packed, str_repeat("\0", 12)) && $packed !== str_repeat("\0", 15)."\1")) {
                return self::allows((string) inet_ntop(substr($packed, 12)));
            }

            return ! in_array($packed, [str_repeat("\0", 16), str_repeat("\0", 15)."\1"], true)
                && ! (ord($packed[0]) === 0xFE && (ord($packed[1]) & 0xC0) === 0x80);
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return preg_match('/^(127|0|169\.254)\./', $host) !== 1;
        }

        return str_contains($host, '.')
            && $host !== 'localhost' && ! str_ends_with($host, '.localhost')
            // Numbers in another form than four decimal ones: an address.
            && preg_match('/^(0x[0-9a-f]+|\d+)(\.(0x[0-9a-f]*|\d*))*$/i', $host) !== 1;
    }
}
