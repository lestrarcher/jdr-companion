<?php
declare(strict_types=1);
namespace App\Dto;

/** Declarative, source-dependent information captured once when a consumable effect is granted. */
final readonly class TemporaryEffectGrant
{
    private function __construct(public string $sourceClass, public array $dieSteps, public array $manualChecks, public array $sourceFeatureBenefits) {}

    public static function fromArray(array $data): self
    {
        if (array_diff(array_keys($data), ['sourceClass', 'dieSteps', 'manualChecks', 'sourceFeatureBenefits'])
            || !is_string($data['sourceClass'] ?? null) || !preg_match('/\A[a-z][a-z0-9-]{0,99}\z/', $data['sourceClass'])
            || !is_array($data['dieSteps'] ?? null) || !array_is_list($data['dieSteps']) || count($data['dieSteps']) < 1 || count($data['dieSteps']) > 20) throw new \InvalidArgumentException('Progression du dé invalide.');
        $previous = 0;
        foreach ($data['dieSteps'] as $step) {
            if (!is_array($step) || count($step) !== 2 || !is_int($step['level'] ?? null) || $step['level'] <= $previous || $step['level'] > 20
                || !in_array($step['sides'] ?? null, [4,6,8,10,12,20], true)) throw new \InvalidArgumentException('Palier de dé invalide.');
            $previous = $step['level'];
        }
        $checks = $data['manualChecks'] ?? [];
        self::texts($checks);
        $variants = $data['sourceFeatureBenefits'] ?? [];
        if (!is_array($variants) || count($variants) > 20) throw new \InvalidArgumentException('Bénéfices de source invalides.');
        foreach ($variants as $slug=>$texts) {
            if (!is_string($slug) || !preg_match('/\A[a-z][a-z0-9-]{0,99}\z/', $slug)) throw new \InvalidArgumentException('Capacité de source invalide.');
            self::texts($texts);
        }
        return new self($data['sourceClass'], $data['dieSteps'], $checks, $variants);
    }

    private static function texts(mixed $texts): void
    {
        if (!is_array($texts) || !array_is_list($texts) || count($texts) > 10
            || array_filter($texts, static fn($t)=>!is_string($t) || trim($t)==='' || mb_strlen($t)>1000)) throw new \InvalidArgumentException('Informations d’attribution invalides.');
    }

    public function die(TemporaryEffectContext $source): ?string
    {
        $sides = null;
        foreach ($this->dieSteps as $step) if ($source->classLevel($this->sourceClass) >= $step['level']) $sides = $step['sides'];
        return $sides === null ? null : 'd'.$sides;
    }

    public function snapshot(TemporaryEffectContext $source, array $benefits): array
    {
        $die = $this->die($source) ?? throw new \DomainException('Niveau de classe insuffisant.');
        foreach ($this->sourceFeatureBenefits as $slug=>$texts) if (in_array($slug, $source->featureSlugs, true)) $benefits = [...$benefits, ...$texts];
        return ['die'=>$die, 'informationalBenefits'=>array_map(static fn(string $text)=>str_replace('{die}', $die, $text), $benefits)];
    }
}
