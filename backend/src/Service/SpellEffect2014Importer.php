<?php

declare(strict_types=1);
namespace App\Service;

use App\Dto\TemporaryEffectDefinition;
use Doctrine\DBAL\Connection;

final class SpellEffect2014Importer
{
    public function __construct(private readonly Connection $db, private readonly TemporaryEffectCatalogue $catalogue) {}

    public function run(array $document, bool $apply = false): array
    {
        if (($document['schemaVersion'] ?? null) !== 1 || ($document['edition'] ?? null) !== '2014'
            || !is_array($document['effects'] ?? null) || !array_is_list($document['effects'])
            || array_diff(array_keys($document), ['schemaVersion', 'edition', 'effects'])) {
            throw new \InvalidArgumentException('Document d’import invalide.');
        }
        $report = $this->db->transactional(function () use ($document, $apply): array {
            $report = ['planned'=>[], 'preserved'=>[], 'review'=>[], 'errors'=>[], 'applied'=>0];
            $seen = $pending = [];
            // Stable lock order across concurrent imports.
            $entries = $document['effects'];
            usort($entries, static fn ($a, $b) => strcmp(is_array($a) && is_string($a['spellImportKey'] ?? null) ? $a['spellImportKey'] : '', is_array($b) && is_string($b['spellImportKey'] ?? null) ? $b['spellImportKey'] : ''));
            foreach ($entries as $entry) {
                $key = is_array($entry) ? ($entry['spellImportKey'] ?? null) : null;
                try {
                    if (!is_string($key) || trim($key) === '' || isset($seen[$key])) throw new \InvalidArgumentException('Clé de sort absente ou dupliquée.');
                    $seen[$key] = true;
                    $required = ['spellImportKey','name','application','maximumTargets','additionalTargetsPerLevel','informationalBenefits','modifiers','endOnShortRest','endOnLongRest'];
                    if (array_diff($required, array_keys($entry)) || array_diff(array_keys($entry), [...$required,'manualEndConditions','equipmentConditions','expectedDefinition'])) throw new \InvalidArgumentException('Champs d’entrée invalides.');
                    if (!in_array($entry['application'], ['on-cast','manual','conditional','delayed'], true) || !is_int($entry['maximumTargets']) || !is_int($entry['additionalTargetsPerLevel'])) throw new \InvalidArgumentException('Application ou ciblage invalide.');
                    $spell = $this->db->fetchAssociative("SELECT *, CASE WHEN concentration THEN 1 ELSE 0 END AS needs_concentration, CASE WHEN multiple_targets THEN 1 ELSE 0 END AS has_multiple_targets FROM spell_definition WHERE import_key=? AND origin='OFFICIAL' AND edition='2014' AND owner_id IS NULL".($apply ? ' FOR UPDATE' : ''), [$key]);
                    if (!$spell) throw new \InvalidArgumentException('Sort officiel 2014 introuvable.');
                    $effectKey = 'import-spell-'.substr(hash('sha256', $key), 0, 32);
                    if (in_array($key, ['aidedd-2014:aide','aidedd-2014:festin-des-heros'], true)) { $report['review'][$key] = 'Moteur spécifique.'; continue; }
                    $existing = $this->db->fetchAllAssociative('SELECT *, CASE WHEN enabled THEN 1 ELSE 0 END AS is_enabled FROM temporary_effect_definition WHERE spell_id=? OR effect_key=? ORDER BY version DESC'.($apply ? ' FOR UPDATE' : ''), [$spell['id'], $effectKey]);
                    $previous = null;
                    if ($existing) {
                        if (!array_key_exists('expectedDefinition', $entry)) { $report['preserved'][] = $key; continue; }
                        $current = $existing[0];
                        if (count(array_unique(array_column($existing, 'effect_key'))) !== 1 || (int)$current['spell_id'] !== (int)$spell['id'] || $current['feature_id'] !== null || $current['owner_id'] !== null || (int)$current['is_enabled'] !== 1) throw new \InvalidArgumentException('Association ambiguë ou définition désactivée.');
                        $previous = json_decode($current['payload'], true, 512, JSON_THROW_ON_ERROR);
                        $effectKey = $current['effect_key'];
                    } elseif (array_key_exists('expectedDefinition', $entry)) {
                        throw new \InvalidArgumentException('Version à enrichir introuvable.');
                    }
                    if ($entry['application'] !== 'on-cast') { $report['review'][$key] = 'Application non automatique : '.$entry['application']; continue; }
                    SpellEffectTargeting::validate($spell, $entry['maximumTargets'], $entry['additionalTargetsPerLevel']);
                    $payload = array_intersect_key($entry, array_flip(['name','informationalBenefits','modifiers','endOnShortRest','endOnLongRest','manualEndConditions','equipmentConditions']));
                    $payload += ['equipmentConditions'=>[], 'manualEndConditions'=>[]];
                    $payload += ['key'=>$effectKey,'version'=>1,'sourceType'=>'spell','sourceKey'=>$key,'target'=>$spell['target_type'] === 'self' ? 'self' : 'character','durationLabel'=>$spell['duration'],'stackingGroup'=>$effectKey,'stackingPolicy'=>'coexist','manualRemoval'=>true,'concentration'=>(int)$spell['needs_concentration'] === 1,'spellApplication'=>['importKey'=>$key,'baseLevel'=>(int)$spell['level'],'maximumTargets'=>$entry['maximumTargets'],'additionalTargetsPerLevel'=>$entry['additionalTargetsPerLevel']]];
                    if ($previous !== null) {
                        if (!is_array($entry['expectedDefinition'])) throw new \InvalidArgumentException('Définition attendue invalide.');
                        TemporaryEffectDefinition::fromArray($entry['expectedDefinition']);
                        // Preserve identity, stacking and any source-specific metadata.
                        $payload = array_replace($previous, $payload, ['version'=>$previous['version'], 'stackingGroup'=>$previous['stackingGroup'], 'stackingPolicy'=>$previous['stackingPolicy'] ?? 'coexist']);
                        if ($previous == $payload) { $report['preserved'][] = $key; continue; }
                        if ($previous != $entry['expectedDefinition']) throw new \InvalidArgumentException('La définition a changé depuis la préparation de cet enrichissement.');
                        $payload['version']++;
                    }
                    TemporaryEffectDefinition::fromArray($payload);
                    $pending[] = [$effectKey, $payload['version'], $spell['id'], json_encode($payload, JSON_THROW_ON_ERROR)];
                    $report['planned'][] = $key;
                } catch (\InvalidArgumentException|\ValueError $e) { $report['errors'][] = (is_string($key) ? $key : '?').': '.$e->getMessage(); }
            }
            if ($apply && !$report['errors']) {
                foreach ($pending as $row) {
                    $this->db->executeStatement('UPDATE temporary_effect_definition SET enabled=false WHERE effect_key=? AND enabled=true', [$row[0]]);
                    $this->db->executeStatement('INSERT INTO temporary_effect_definition (effect_key, version, spell_id, payload, enabled) VALUES (?, ?, ?, CAST(? AS jsonb), true)', $row);
                }
                $report['applied'] = count($pending);
            }
            return $report;
        });
        if ($report['applied']) $this->catalogue->reset();
        return $report;
    }
}
