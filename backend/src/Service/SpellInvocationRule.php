<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Beast;
use App\Enum\{ControlledCreatureKind, CreatureType};
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/** Version 1: a selection of existing catalogue profiles, not a dynamic stat-block formula. */
final class SpellInvocationRule
{
    public const MAX_OPTIONS = 16;

    /** Canonical configuration, independent of character or spell names. */
    public static function normalize(array $rule, int $baseLevel, bool $concentration): array
    {
        self::keys($rule, ['kind','selectionMode','durationMinutes','concentrationEnd','zeroHp','quantityTiers','options']);
        if ($baseLevel < 0 || $baseLevel > 9) self::invalid('Niveau de sort invalide.');
        if (!is_string($rule['kind']) || ControlledCreatureKind::tryFrom($rule['kind']) === null) self::invalid('Type de groupe invalide.');
        if (!in_array($rule['selectionMode'], ['player','gm'], true)) self::invalid('Mode de sélection invalide.');
        if ($rule['durationMinutes'] !== null) self::integer($rule['durationMinutes'],1,1000000,'Durée');
        if (!in_array($rule['concentrationEnd'], ['none','manual','end','release'], true)
            || ($concentration ? $rule['concentrationEnd'] === 'none' : $rule['concentrationEnd'] !== 'none')) {
            self::invalid('Politique de concentration incompatible avec le sort.');
        }
        if (!in_array($rule['zeroHp'], ['manual','end'], true)) self::invalid('Politique à 0 PV invalide.');

        $tiers = $rule['quantityTiers'];
        self::list($tiers, 0, 9, 'Paliers de quantité');
        $multipliers = [];
        foreach ($tiers as $tier) {
            if (!is_array($tier)) self::invalid('Palier invalide.');
            self::keys($tier, ['level','multiplier']);
            $level = self::integer($tier['level'], $baseLevel + 1, 9,'Niveau de palier');
            $multiplier = self::integer($tier['multiplier'], 1, ControlledCreatureCommands::MAX_GROUP_SIZE,'Multiplicateur');
            if (isset($multipliers[$level])) self::invalid('Niveau de palier dupliqué.');
            $multipliers[$level] = $multiplier;
        }
        ksort($multipliers, SORT_NUMERIC);
        $quantityTiers = [];
        foreach ($multipliers as $level=>$multiplier) $quantityTiers[] = ['level'=>$level,'multiplier'=>$multiplier];

        $options = $rule['options'];
        self::list($options, 1, self::MAX_OPTIONS, 'Options');
        $keys = [];
        $normalized = [];
        foreach ($options as $option) {
            if (!is_array($option)) self::invalid('Option invalide.');
            self::keys($option, ['key','label','quantity','maximumChallengeRating','challengeRatingPerLevel','creatureTypes','requiredSubtypes','referenceSlugs']);
            $key = self::slug($option['key'],40,'Clé d’option');
            if (isset($keys[$key])) self::invalid('Clé d’option dupliquée.');
            $keys[$key] = true;
            $label = $option['label'];
            if (!is_string($label) || trim($label) === '' || mb_strlen(trim($label)) > 120) self::invalid('Libellé d’option invalide.');
            $quantity = self::integer($option['quantity'],1,ControlledCreatureCommands::MAX_GROUP_SIZE,'Quantité');
            if ($quantity * max([1,...array_values($multipliers)]) > ControlledCreatureCommands::MAX_GROUP_SIZE) self::invalid('Quantité maximale dépassée à un palier.');
            $fp = $option['maximumChallengeRating'];
            if ($fp !== null && self::challengeUnits($fp) === null) self::invalid('FP maximum invalide.');
            $perLevel = self::integer($option['challengeRatingPerLevel'],0,30,'Progression du FP');
            if ($fp === null && $perLevel !== 0) self::invalid('La progression du FP exige un FP de base.');
            if ($fp !== null && self::challengeUnits($fp) + 8*$perLevel*(9-$baseLevel) > 240) self::invalid('FP supérieur à 30 à un niveau d’incantation.');
            $types = $option['creatureTypes'];
            self::list($types,1,count(CreatureType::cases()),'Types de créature');
            foreach ($types as $type) if (!is_string($type) || CreatureType::tryFrom($type) === null) self::invalid('Type de créature inconnu.');
            self::unique($types,'Types de créature');
            sort($types,SORT_STRING);
            $subtypes = self::slugList($option['requiredSubtypes'], 12, 40, 'Sous-types');
            $slugs = self::slugList($option['referenceSlugs'], 64, 120, 'Références autorisées');
            $normalized[] = ['key'=>$key, 'label'=>trim($label), 'quantity'=>$quantity,
                'maximumChallengeRating'=>$fp, 'challengeRatingPerLevel'=>$perLevel,
                'creatureTypes'=>$types,'requiredSubtypes'=>$subtypes,'referenceSlugs'=>$slugs];
        }
        return ['kind'=>$rule['kind'],'selectionMode'=>$rule['selectionMode'],'durationMinutes'=>$rule['durationMinutes'],
            'concentrationEnd'=>$rule['concentrationEnd'],'zeroHp'=>$rule['zeroHp'],'quantityTiers'=>$quantityTiers,'options'=>$normalized];
    }

    /** 1/8 FP is one unit. No float comparisons or user-supplied expressions. */
    public static function challengeUnits(mixed $rating): ?int
    {
        if (!is_string($rating)) return null;
        return match ($rating) {
            '1/8'=>1, '1/4'=>2, '1/2'=>4,
            default=>preg_match('/\A(?:[0-9]|[12][0-9]|30)\z/', $rating) ? (int)$rating*8 : null,
        };
    }

    /** Scaling uses the actual server-validated casting level, not the character's level. */
    public static function resolve(array $rule, int $baseLevel, int $castingLevel): array
    {
        if ($castingLevel < $baseLevel || $castingLevel > 9) self::invalid('Niveau d’incantation invalide.');
        $multiplier = 1;
        foreach ($rule['quantityTiers'] as $tier) if ($tier['level'] <= $castingLevel) $multiplier = $tier['multiplier'];
        $options = [];
        foreach ($rule['options'] as $option) {
            $units = $option['maximumChallengeRating'] === null ? null :
                self::challengeUnits($option['maximumChallengeRating']) + 8*$option['challengeRatingPerLevel']*($castingLevel-$baseLevel);
            $options[] = [
                ...$option, 'quantity'=>$option['quantity']*$multiplier, 'maximumChallengeUnits'=>$units,
                'maximumChallengeRating'=>$units === null ? null : self::formatUnits($units),
            ];
        }
        return $options;
    }

    /** Called only with references already scoped to the campaign owner. */
    public static function allows(array $option, Beast $reference): bool
    {
        if (!ControlledCreatureProfiles::isComplete($reference) || !in_array($reference->getCreatureType()->value,$option['creatureTypes'],true)
            || array_diff($option['requiredSubtypes'],$reference->getCreatureSubtypes())
            || ($option['referenceSlugs'] !== [] && !in_array($reference->getSlug(),$option['referenceSlugs'],true))) return false;
        $maximum = $option['maximumChallengeUnits'];
        if ($maximum === null) return true;
        $fp = self::challengeUnits($reference->getChallengeRating());
        return $fp !== null && $fp <= $maximum;
    }

    public static function normalizeSelection(array $selection): array
    {
        self::keys($selection,['optionKey','entries']);
        $key = self::slug($selection['optionKey'],40,'Option');
        self::list($selection['entries'],1,ControlledCreatureCommands::MAX_GROUP_SIZE,'Créatures sélectionnées');
        $seen = []; $total = 0; $entries = [];
        foreach ($selection['entries'] as $entry) {
            if (!is_array($entry)) self::invalid('Créature sélectionnée invalide.');
            self::keys($entry,['referenceId','quantity'],['rolledHitPoints']);
            $id = self::integer($entry['referenceId'],1,2147483647,'Référence');
            if (isset($seen[$id])) self::invalid('Regroupez les individus de même profil dans une seule entrée.');
            $seen[$id] = true;
            $quantity = self::integer($entry['quantity'],1,ControlledCreatureCommands::MAX_GROUP_SIZE,'Quantité');
            $total += $quantity;
            if ($total > ControlledCreatureCommands::MAX_GROUP_SIZE) self::invalid('Quantité maximale dépassée.');
            $normalized = ['referenceId'=>$id,'quantity'=>$quantity];
            if (array_key_exists('rolledHitPoints',$entry)) {
                $rolls = $entry['rolledHitPoints'];
                self::list($rolls,$quantity,$quantity,'Totaux des dés de vie');
                foreach ($rolls as $roll) self::integer($roll,1,100000,'Total des dés de vie');
                $normalized['rolledHitPoints'] = $rolls;
            }
            $entries[] = $normalized;
        }
        usort($entries, static fn(array $a,array $b): int => $a['referenceId'] <=> $b['referenceId']);
        return ['optionKey'=>$key,'entries'=>$entries];
    }

    /** Select exactly one option and its configured number of individuals, possibly mixed. */
    public static function validateSelection(array $option, array $selection, array $references): array
    {
        $selection = self::normalizeSelection($selection);
        if ($selection['optionKey'] !== $option['key'] || array_sum(array_column($selection['entries'],'quantity')) !== $option['quantity']) {
            self::invalid('Nombre de créatures incompatible avec cette option.');
        }
        $byId = [];
        foreach ($references as $reference) $byId[$reference->getId()] = $reference;
        $result = [];
        foreach ($selection['entries'] as $entry) {
            $reference = $byId[$entry['referenceId']] ?? null;
            if (!$reference || !self::allows($option,$reference)) self::invalid('Une créature sélectionnée est indisponible ou inadmissible.');
            $maxima = [];
            for ($i=0; $i<$entry['quantity']; ++$i) {
                $maxima[] = ControlledCreatureProfiles::maximum(['statBlock'=>$reference->getStatBlock()],$entry['rolledHitPoints'][$i] ?? null);
            }
            $result[] = ['referenceId'=>$entry['referenceId'],'quantity'=>$entry['quantity'],'maximumHitPoints'=>$maxima];
        }
        return $result;
    }

    private static function formatUnits(int $units): string
    {
        if ($units % 8 === 0) return (string) intdiv($units,8);
        if (in_array($units,[1,2,4],true)) return '1/'.intdiv(8,$units);
        // Upcasting a fractional FP by an integer yields a rational threshold.
        // Match existing catalogue ratings by exact units, not this presentation label.
        $denominator = ($units % 4 === 0 ? 2 : ($units % 2 === 0 ? 4 : 8));
        return intdiv($units,intdiv(8,$denominator)).'/'.$denominator;
    }

    private static function integer(mixed $value,int $min,int $max,string $label): int
    {
        if (!is_int($value) || $value < $min || $value > $max) self::invalid($label.' invalide.');
        return $value;
    }
    private static function slug(mixed $value,int $max,string $label): string
    {
        if (!is_string($value) || strlen($value)>$max || !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $value)) self::invalid($label.' invalide.');
        return $value;
    }
    private static function slugList(mixed $values,int $maxItems,int $maxLength,string $label): array
    {
        self::list($values,0,$maxItems,$label);
        foreach ($values as $value) self::slug($value,$maxLength,$label);
        self::unique($values,$label); sort($values,SORT_STRING);
        return $values;
    }
    private static function unique(array $values,string $label): void
    {
        if (count(array_unique($values))!==count($values)) self::invalid($label.' en double.');
    }
    private static function list(mixed $value,int $min,int $max,string $label): void
    {
        if (!is_array($value) || !array_is_list($value) || count($value)<$min || count($value)>$max) self::invalid($label.' invalide.');
    }
    private static function keys(array $value,array $required,array $optional=[]): void
    {
        if (array_diff($required,array_keys($value)) || array_diff(array_keys($value),[...$required,...$optional])) self::invalid('Champs de règle ou de sélection invalides.');
    }
    private static function invalid(string $message): never
    {
        throw new UnprocessableEntityHttpException($message);
    }
}
