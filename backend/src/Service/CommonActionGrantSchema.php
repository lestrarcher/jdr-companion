<?php
declare(strict_types=1);

namespace App\Service;

/** Metadata for existing turn rules. No executable expressions or arbitrary handler names. */
final class CommonActionGrantSchema
{
    public const ACTIONS = ['dash', 'disengage', 'hide', 'dodge', 'help', 'object', 'attack', 'shove', 'sleight-of-hand', 'thieves-tools', 'search', 'ready'];
    public const SECTIONS = ['action', 'bonus', 'reaction', 'free', 'special'];

    public static function validate(mixed $value, bool $feature = true): ?array
    {
        if ($value === null) return null;
        $data = self::object($value, ['hideParent', 'grants']);
        if (!is_bool($data['hideParent'] ?? null) || (!$feature && $data['hideParent'])) self::invalid();
        $grants = $data['grants'] ?? null;
        if (!is_array($grants) || !array_is_list($grants) || count($grants) > 30) self::invalid();
        $seen = [];
        $result = [];
        foreach ($grants as $grant) {
            $entry = self::object($grant, ['action', 'section', 'cost', 'condition', 'effect']);
            $action = $entry['action'] ?? null;
            $section = $entry['section'] ?? null;
            $cost = $entry['cost'] ?? null;
            if (!in_array($action, self::ACTIONS, true) || !in_array($section, self::SECTIONS, true)
                || !is_int($cost) || $cost < 0 || $cost > 100 || (!$feature && $cost !== 0)) self::invalid();
            $key = $section.':'.$action;
            if (isset($seen[$key])) self::invalid();
            $seen[$key] = true;
            $condition = self::optionalText($entry['condition'] ?? null);
            $effect = self::optionalText($entry['effect'] ?? null);
            // A granted attack/shove is not automatically a regular Attack action.
            if (in_array($action, ['attack','shove'], true) && $effect === '') self::invalid();
            $result[] = ['action'=>$action, 'section'=>$section, 'cost'=>$cost, 'condition'=>$condition, 'effect'=>$effect];
        }
        return $result === [] ? null : ['hideParent'=>$data['hideParent'], 'grants'=>$result];
    }

    private static function object(mixed $value, array $keys): array
    {
        if ($value instanceof \stdClass) $value = (array) $value;
        if (!is_array($value) || array_is_list($value) || array_diff(array_keys($value), $keys) !== []) self::invalid();
        return $value;
    }

    private static function optionalText(mixed $value): string
    {
        if (!is_string($value) || mb_strlen($value) > 1000 || str_contains($value, "\0")) self::invalid();
        return trim($value);
    }

    public static function requiresCounter(?array $configuration): bool
    {
        foreach ($configuration['grants'] ?? [] as $grant) if ($grant['cost'] > 0) return true;
        return false;
    }

    private static function invalid(): never
    {
        throw new \InvalidArgumentException('Actions accordées invalides : vérifiez les actions, coûts, conditions et doublons. Une attaque ou bousculade exige un effet explicite.');
    }
}
