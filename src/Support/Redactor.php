<?php

declare(strict_types=1);

namespace AgenticGraph\Vector\Support;

use Error;
use Exception;
use Illuminate\Http\Client\RequestException;
use ReflectionProperty;
use Throwable;

/**
 * Keeps the user, the password, the query values and the keys of a service out of error messages. It removes them from
 * every URL in the text, and it removes the configured ones also where a service repeats them without the URL.
 */
final class Redactor
{
    private const MASK = '***';

    /** A shorter value is only removed inside a URL, because it can be a part of any word. */
    private const MIN_LENGTH = 4;

    /**
     * @param  array<array-key, mixed>  ...$configs  the entries of the service: `url`, and every key, token, secret or password
     */
    public static function text(string $text, array ...$configs): string
    {
        $secrets = self::secrets($configs);

        // The HTTP client cuts a long answer, possibly in the middle of a secret.
        foreach ($secrets as $secret) {
            for ($length = strlen($secret) - 1; $length >= self::MIN_LENGTH; $length--) {
                $text = str_replace(substr($secret, 0, $length).' (truncated...)', self::MASK.' (truncated...)', $text);
            }
        }

        $text = strtr($text, array_fill_keys($secrets, self::MASK));

        // Up to the last @: a password can hold one. A URL in a JSON text has escaped slashes.
        return (string) preg_replace(
            ['~(:\\\\?/\\\\?/)[^\s"<>]*@~', '~(:\\\\?/\\\\?/[^\s"<>?#]*[?#])[^\s"<>]+~'],
            ['$1'.self::MASK.'@', '$1'.self::MASK],
            $text,
        );
    }

    /**
     * The same exception, without the secrets in its message and in the messages of its previous exceptions. The type,
     * the response and the stack stay, so the retry rules and core's rule for system errors see no difference.
     *
     * @template TException of Throwable
     *
     * @param  TException  $exception
     * @param  array<array-key, mixed>  ...$configs
     * @return TException
     */
    public static function exception(Throwable $exception, array ...$configs): Throwable
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof RequestException) {
                $current->report(); // Laravel writes the message again at the first report(), so let it do that now.
            }

            (new ReflectionProperty($current instanceof Error ? Error::class : Exception::class, 'message'))
                ->setValue($current, self::text($current->getMessage(), ...$configs));
        }

        return $exception;
    }

    /**
     * @param  array<array-key, array<array-key, mixed>>  $configs
     * @return list<string>
     */
    private static function secrets(array $configs): array
    {
        $secrets = [];

        foreach ($configs as $config) {
            foreach ($config as $key => $value) {
                if (! is_string($value)) {
                    continue;
                }

                if ($key === 'url') {
                    // Not parse_url(): it gives nothing for a URL that is not valid.
                    $user = preg_match('~^(?:[a-z][a-z0-9+.-]*://)?(.*)@~is', $value, $match) === 1 ? $match[1] : '';
                    parse_str(explode('#', explode('?', $value, 2)[1] ?? '', 2)[0], $query);
                    array_push($secrets, $user, ...explode(':', $user, 2));
                    array_walk_recursive($query, static function (string $value) use (&$secrets): void {
                        $secrets[] = $value;
                    });
                } elseif (preg_match('/key|token|secret|password/i', (string) $key) === 1) {
                    $secrets[] = $value;
                }
            }
        }

        $forms = [];

        foreach ($secrets as $secret) {
            array_push($forms, $secret, rawurldecode($secret), rawurlencode($secret), urlencode($secret), substr((string) json_encode($secret), 1, -1));
        }

        return array_values(array_unique(array_filter($forms, static fn (string $form): bool => strlen($form) >= self::MIN_LENGTH)));
    }
}
