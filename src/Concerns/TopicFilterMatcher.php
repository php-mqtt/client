<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Concerns;

/**
 * Shared MQTT topic filter matching logic.
 *
 * Used by both the runtime {@see \PhpMqtt\Client\Subscription} DTO and durable
 * {@see \PhpMqtt\Client\Persistence\SubscriptionRecord} snapshots so matching behaves identically everywhere.
 *
 * @package PhpMqtt\Client\Concerns
 */
final class TopicFilterMatcher
{
    /**
     * Converts a topic filter into a regular expression.
     */
    public static function regexify(string $topicFilter): string
    {
        // If the topic filter is for a shared subscription, we remove the shared subscription prefix as well as the group name
        // from the topic filter. To do so, we look for the $share keyword and then try to find the second topic separator to
        // calculate the substring containing the actual topic filter.
        // Note: shared subscriptions always have the form: $share/<group>/<topic>
        if (str_starts_with(haystack: $topicFilter, needle: '$share/')
            && ($separatorIndex = strpos(haystack: $topicFilter, needle: '/', offset: 7)) !== false) {
            $topicFilter = substr($topicFilter, $separatorIndex + 1);
        }

        // A leading wildcard must not match topics starting with a dollar sign.
        $pattern = str_starts_with(haystack: $topicFilter, needle: '+') || $topicFilter === '#' ? '(?!\$)' : '';

        $levels = explode(separator: '/', string: $topicFilter);
        foreach ($levels as $index => $level) {
            if ($level === '#' && $index === array_key_last($levels)) {
                // A trailing /# also matches the parent topic itself.
                $pattern .= $index === 0 ? '(.*)' : '(?:/(.*))?';
                break;
            }

            if ($index > 0) {
                $pattern .= '/';
            }

            $pattern .= $level === '+' ? '([^/]*)' : preg_quote(str: $level, delimiter: '~');
        }

        return '~^' . $pattern . '$~sD';
    }

    /**
     * Matches the given topic name against the given topic filter.
     */
    public static function matches(string $topicFilter, string $topicName): bool
    {
        return (bool) preg_match(self::regexify($topicFilter), $topicName);
    }

    /**
     * Returns all matched wildcards of the given topic filter, taken from the given topic name.
     * One entry is returned per wildcard. A wildcard spanning multiple levels of a topic returns all parts as one string.
     *
     * @return string[]
     */
    public static function matchedWildcards(string $topicFilter, string $topicName): array
    {
        if (!preg_match(self::regexify($topicFilter), $topicName, $matches)) {
            return [];
        }

        return array_slice(array: $matches, offset: 1);
    }
}
