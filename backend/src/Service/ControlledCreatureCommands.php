<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ControlledCreature;
use App\Enum\{ControlledCreatureControl, ControlledCreatureKind, ControlledCreaturePresence};
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/** Strict request shapes. No client-supplied profiles, costs, max HP or control of another group. */
final class ControlledCreatureCommands
{
    public const MAX_GROUP_SIZE = 64;
    public const MAX_GROUPS = 32;
    public const MAX_ACTIVE_CREATURES = 256;

    public static function creation(array $payload): array
    {
        self::keys($payload, ['requestId','name','kind','sourceLabel','entries'], ['durationMinutes']);
        $request = $payload['requestId'];
        if (!is_string($request) || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $request)) {
            self::invalid('Identifiant de création invalide.');
        }
        $kind = self::enumValue($payload['kind'], ControlledCreatureKind::class, 'Type de groupe');
        if (in_array($kind,[ControlledCreatureKind::Familiar,ControlledCreatureKind::Mount],true)) self::invalid('Un familier ou un destrier doit être invoqué par son sort.');
        $duration = $payload['durationMinutes'] ?? null;
        if ($duration !== null) self::integer($duration, 1, 1000000, 'Durée');
        $entries = $payload['entries'];
        if (!is_array($entries) || !array_is_list($entries) || count($entries) < 1 || count($entries) > self::MAX_GROUP_SIZE) self::invalid('Liste de créatures invalide.');
        $normalized = [];
        $total = 0;
        foreach ($entries as $entry) {
            if (!is_array($entry)) self::invalid('Créature invalide.');
            self::keys($entry, ['referenceId','quantity'], ['name','appearance','personality','rolledHitPoints','control']);
            $referenceId = self::integer($entry['referenceId'], 1, 2147483647, 'Référence');
            $quantity = self::integer($entry['quantity'], 1, self::MAX_GROUP_SIZE, 'Quantité');
            $total += $quantity;
            if ($total > self::MAX_GROUP_SIZE) self::invalid('Un groupe peut contenir au maximum '.self::MAX_GROUP_SIZE.' créatures.');
            $rolls = $entry['rolledHitPoints'] ?? null;
            if ($rolls !== null) {
                if (!is_array($rolls) || !array_is_list($rolls) || count($rolls) !== $quantity) self::invalid('Renseignez un total de dés par créature.');
                foreach ($rolls as $roll) self::integer($roll, 1, ControlledCreature::MAX_HIT_POINTS, 'Total de dés');
            }
            $normalized[] = [
                'referenceId'=>$referenceId, 'quantity'=>$quantity,
                'name'=>self::optionalText($entry['name'] ?? null, 160, 'Nom individuel'),
                'appearance'=>self::optionalText($entry['appearance'] ?? null, 160, 'Apparence'),
                'personality'=>self::optionalText($entry['personality'] ?? null, 1000, 'Personnalité'),
                'control'=>self::enumValue(array_key_exists('control', $entry) ? $entry['control'] : 'player', ControlledCreatureControl::class, 'Contrôle')->value,
                'rolledHitPoints'=>$rolls,
            ];
        }
        return [
            'requestId'=>strtolower($request), 'name'=>self::text($payload['name'], 160, 'Nom du groupe'),
            'kind'=>$kind->value, 'sourceLabel'=>self::text($payload['sourceLabel'], 200, 'Origine'),
            'durationMinutes'=>$duration, 'entries'=>$normalized,
        ];
    }

    public static function individualAction(array $payload): array
    {
        $action = $payload['action'] ?? null;
        $key = match ($action) {
            'damage','heal','temporary-hp' => 'amount',
            'rename' => 'name',
            'set-presence' => 'presence',
            'set-control' => 'control',
            'end' => null,
            default => self::invalid('Action de créature inconnue.'),
        };
        self::keys($payload, $key === null ? ['revision','action'] : ['revision','action',$key]);
        $revision = self::integer($payload['revision'], 1, 2147483647, 'Révision');
        $value = match ($action) {
            'damage','heal','temporary-hp' => self::integer($payload['amount'], $action === 'temporary-hp' ? 0 : 1, ControlledCreature::MAX_HIT_POINTS, 'Montant'),
            'rename' => self::text($payload['name'], 160, 'Nom'),
            'set-presence' => self::enumValue($payload['presence'], ControlledCreaturePresence::class, 'Présence')->value,
            'set-control' => self::enumValue($payload['control'], ControlledCreatureControl::class, 'Contrôle')->value,
            'end' => null,
        };
        if ($action === 'set-presence' && $value === ControlledCreaturePresence::Ended->value) self::invalid('Utilisez l’action de fin.');
        return ['revision'=>$revision, 'action'=>$action, 'value'=>$value];
    }

    public static function endGroup(array $payload): int
    {
        self::keys($payload, ['revision']);
        return self::integer($payload['revision'], 1, 2147483647, 'Révision');
    }

    private static function keys(array $payload, array $required, array $optional = []): void
    {
        if (array_diff($required, array_keys($payload)) || array_diff(array_keys($payload), [...$required,...$optional])) self::invalid('Champs de commande invalides.');
    }

    private static function text(mixed $value, int $max, string $label): string
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > $max) self::invalid($label.' invalide.');
        return trim($value);
    }

    private static function optionalText(mixed $value, int $max, string $label): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) return null;
        return self::text($value, $max, $label);
    }

    private static function integer(mixed $value, int $min, int $max, string $label): int
    {
        if (!is_int($value) || $value < $min || $value > $max) self::invalid($label.' invalide.');
        return $value;
    }

    private static function enumValue(mixed $value, string $type, string $label): \BackedEnum
    {
        $parsed = is_string($value) ? $type::tryFrom($value) : null;
        if ($parsed === null) self::invalid($label.' invalide.');
        return $parsed;
    }

    private static function invalid(string $message): never
    {
        throw new UnprocessableEntityHttpException($message);
    }
}
