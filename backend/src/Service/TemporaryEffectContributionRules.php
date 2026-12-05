<?php
declare(strict_types=1);
namespace App\Service;

use App\Dto\TemporaryEffectContext;

/** Conditional contribution rules do not end the underlying effect. */
final class TemporaryEffectContributionRules
{
    public static function validate(array $rules): void
    {
        $conditions = array_key_exists('conditions', $rules) ? $rules['conditions'] : [];
        if (!is_array($conditions) || !array_is_list($conditions) || count($conditions) > 10) throw new \InvalidArgumentException('Conditions invalides.');
        foreach ($conditions as $condition) if (!is_string($condition) || !preg_match('/\A(?:no-heavy-armor|(?:feature|not-feature):[a-z][a-z0-9-]{0,99})\z/', $condition)) throw new \InvalidArgumentException('Condition inconnue.');
        if (array_key_exists('classScaling', $rules)) {
            $scaling = $rules['classScaling'];
            if (!is_array($scaling) || array_diff(array_keys($scaling), ['class', 'steps']) || !is_string($scaling['class'] ?? null) || !preg_match('/\A[a-z][a-z0-9-]{0,99}\z/', $scaling['class']) || !is_array($scaling['steps'] ?? null) || !array_is_list($scaling['steps']) || !$scaling['steps']) throw new \InvalidArgumentException('Progression invalide.');
            $previous = 0;
            foreach ($scaling['steps'] as $step) {
                if (!is_array($step) || count($step) !== 2 || !is_int($step['level'] ?? null) || $step['level'] <= $previous || $step['level'] > 20 || !is_int($step['value'] ?? null) || $step['value'] < 1 || $step['value'] > 30) throw new \InvalidArgumentException('Palier invalide.');
                $previous = $step['level'];
            }
        }
    }

    public static function applies(array $rules, TemporaryEffectContext $context): bool
    {
        foreach ($rules['conditions'] ?? [] as $condition) {
            if ($condition === 'no-heavy-armor' && in_array($context->armorType, ['heavy', 'unknown'], true)) return false;
            if (str_starts_with($condition, 'feature:') && !in_array(substr($condition, 8), $context->featureSlugs, true)) return false;
            if (str_starts_with($condition, 'not-feature:') && in_array(substr($condition, 12), $context->featureSlugs, true)) return false;
        }
        return true;
    }
}
