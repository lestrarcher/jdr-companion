<?php

declare(strict_types=1);
namespace App\Service;

use Doctrine\DBAL\Connection;

/** Fixed, reviewed catalogue release; no character repository or runtime synchronization. */
final readonly class OfficialSpellEffectsRelease
{
    public function __construct(private Connection $db, private SpellEffect2014Importer $importer, private TemporaryEffectCatalogue $catalogue) {}

    public function run(string $directory, bool $apply = false): array
    {
        $read = static fn (string $file): array => json_decode((string)file_get_contents($directory.'/'.$file), true, 512, JSON_THROW_ON_ERROR);
        $targets = $read('dnd-2014-effect-targets-reviewed.json');
        $files = ['dnd-2014-spell-effects-baseline.json', 'dnd-2014-spell-effects.json', 'dnd-2014-spell-effects-lot2.json', 'dnd-2014-spell-effects-lot3.json', 'dnd-2014-spell-effects-enrichment.json'];
        $documents = [];
        foreach ($files as $file) $documents[$file] = $read($file);
        $this->db->beginTransaction();
        try {
            // Dry-runs use private copies, including for a database where the first lots
            // have not yet been imported. No public sequence or catalogue row is written.
            if (!$apply) {
                foreach (['spell_definition', 'temporary_effect_definition'] as $table) {
                    $this->db->executeStatement('CREATE TEMP TABLE '.$table.' ON COMMIT DROP AS TABLE '.$table);
                }
            }
            $report = ['mode'=>$apply ? 'apply' : 'dry-run', 'targetingUpdated'=>[], 'imports'=>[]];
            if (($targets['schemaVersion'] ?? null) !== 1 || ($targets['edition'] ?? null) !== '2014' || !is_array($targets['targets'] ?? null)) throw new \InvalidArgumentException('Ciblage du lot invalide.');
            $seen = [];
            foreach ($targets['targets'] as $target) {
                $key = $target['importKey'];
                if (isset($seen[$key])) throw new \InvalidArgumentException('Ciblage dupliqué : '.$key);
                $seen[$key] = true;
                $rows = $this->db->fetchAllAssociative("SELECT *, CASE WHEN multiple_targets THEN 1 ELSE 0 END AS has_multiple_targets FROM spell_definition WHERE import_key=? AND origin='OFFICIAL' AND edition='2014' AND owner_id IS NULL ORDER BY id FOR UPDATE", [$key]);
                if (count($rows) !== 1) throw new \InvalidArgumentException('Sort absent ou ambigu : '.$key);
                $spell = $rows[0];
                $multiple = $target['maximumTargets'] > 1;
                $progression = $target['additionalTargetsPerLevel'] > 0 ? 'slot' : null;
                $threshold = $progression === null ? null : $target['level']+1;
                if ((int)$spell['level'] !== $target['level']
                    || ($spell['target_type'] !== null && $spell['target_type'] !== $target['targetType'])
                    || ($spell['multiple_targets_progression'] !== null && $spell['multiple_targets_progression'] !== $progression)
                    || ($spell['multiple_targets_threshold'] !== null && (int)$spell['multiple_targets_threshold'] !== $threshold)
                    || ((int)$spell['has_multiple_targets'] === 1 && !$multiple)) {
                    throw new \InvalidArgumentException('Conflit de ciblage existant : '.$key);
                }
                $desired = array_replace($spell, ['target_type'=>$target['targetType'], 'has_multiple_targets'=>$multiple ? 1 : 0, 'multiple_targets_progression'=>$progression, 'multiple_targets_threshold'=>$threshold]);
                SpellEffectTargeting::validate($desired, $target['maximumTargets'], $target['additionalTargetsPerLevel']);
                if ($spell['target_type'] !== $desired['target_type'] || (int)$spell['has_multiple_targets'] !== $desired['has_multiple_targets'] || $spell['multiple_targets_progression'] !== $progression || ($spell['multiple_targets_threshold'] === null ? null : (int)$spell['multiple_targets_threshold']) !== $threshold) {
                    $this->db->executeStatement('UPDATE spell_definition SET target_type=?, multiple_targets=CAST(? AS boolean), multiple_targets_progression=?, multiple_targets_threshold=? WHERE id=?', [$desired['target_type'], $multiple ? 'true' : 'false', $progression, $threshold, $spell['id']]);
                    $report['targetingUpdated'][] = $key;
                }
            }
            foreach ($documents as $file => $document) {
                $result = $this->importer->run($document, true);
                $report['imports'][$file] = $result;
                if ($result['errors'] || $result['review']) throw new \RuntimeException($file.': '.json_encode($result, JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            }
            // Validate preserved editor definitions too: preserving history must not
            // silently hide a targeting mismatch in this release.
            foreach ($targets['targets'] as $target) {
                $activeCount = (int)$this->db->fetchOne("SELECT count(*) FROM temporary_effect_definition e JOIN spell_definition s ON s.id=e.spell_id WHERE s.import_key=? AND s.origin='OFFICIAL' AND s.edition='2014' AND s.owner_id IS NULL AND e.enabled=true", [$target['importKey']]);
                $definition = $this->catalogue->forSpell($target['importKey']);
                if ($activeCount !== 1 || $definition === null || $definition->target !== ($target['targetType'] === 'self' ? 'self' : 'character')
                    || $definition->spellApplication['baseLevel'] !== $target['level']
                    || $definition->spellApplication['maximumTargets'] !== $target['maximumTargets']
                    || $definition->spellApplication['additionalTargetsPerLevel'] !== $target['additionalTargetsPerLevel']) throw new \RuntimeException('Définition et ciblage incompatibles : '.$target['importKey']);
            }
            $report['spellDefinitions'] = (int)$this->db->fetchOne("SELECT count(DISTINCT spell_id) FROM temporary_effect_definition WHERE enabled=true AND spell_id IS NOT NULL");
            $report['activeDefinitions'] = (int)$this->db->fetchOne('SELECT count(*) FROM temporary_effect_definition WHERE enabled=true');
            $apply ? $this->db->commit() : $this->db->rollBack();
            return $report;
        } catch (\Throwable $e) {
            if ($this->db->isTransactionActive()) $this->db->rollBack();
            throw $e;
        } finally {
            $this->catalogue->reset();
        }
    }
}
