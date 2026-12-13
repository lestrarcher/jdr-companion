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
                    if (array_diff($required, array_keys($entry)) || array_diff(array_keys($entry), [...$required,'manualEndConditions','equipmentConditions'])) throw new \InvalidArgumentException('Champs d’entrée invalides.');
                    if (!in_array($entry['application'], ['on-cast','manual','conditional','delayed'], true) || !is_int($entry['maximumTargets']) || !is_int($entry['additionalTargetsPerLevel'])) throw new \InvalidArgumentException('Application ou ciblage invalide.');
                    $spell = $this->db->fetchAssociative("SELECT *, CASE WHEN concentration THEN 1 ELSE 0 END AS needs_concentration, CASE WHEN multiple_targets THEN 1 ELSE 0 END AS has_multiple_targets FROM spell_definition WHERE import_key=? AND origin='OFFICIAL' AND edition='2014' AND owner_id IS NULL".($apply ? ' FOR UPDATE' : ''), [$key]);
                    if (!$spell) throw new \InvalidArgumentException('Sort officiel 2014 introuvable.');
                    $effectKey = 'import-spell-'.substr(hash('sha256', $key), 0, 32);
                    if ($this->db->fetchOne('SELECT 1 FROM temporary_effect_definition WHERE spell_id=? OR effect_key=? LIMIT 1', [$spell['id'], $effectKey])) { $report['preserved'][] = $key; continue; }
                    if (in_array($key, ['aidedd-2014:aide','aidedd-2014:festin-des-heros'], true)) { $report['review'][$key] = 'Moteur spécifique.'; continue; }
                    if ($entry['application'] !== 'on-cast') { $report['review'][$key] = 'Application non automatique : '.$entry['application']; continue; }
                    SpellEffectTargeting::validate($spell, $entry['maximumTargets'], $entry['additionalTargetsPerLevel']);
                    $payload = array_intersect_key($entry, array_flip(['name','informationalBenefits','modifiers','endOnShortRest','endOnLongRest','manualEndConditions','equipmentConditions']));
                    $payload += ['equipmentConditions'=>[], 'manualEndConditions'=>[]];
                    $payload += ['key'=>$effectKey,'version'=>1,'sourceType'=>'spell','sourceKey'=>$key,'target'=>$spell['target_type'] === 'self' ? 'self' : 'character','durationLabel'=>$spell['duration'],'stackingGroup'=>$effectKey,'stackingPolicy'=>'coexist','manualRemoval'=>true,'concentration'=>(int)$spell['needs_concentration'] === 1,'spellApplication'=>['importKey'=>$key,'baseLevel'=>(int)$spell['level'],'maximumTargets'=>$entry['maximumTargets'],'additionalTargetsPerLevel'=>$entry['additionalTargetsPerLevel']]];
                    TemporaryEffectDefinition::fromArray($payload);
                    $pending[] = [$effectKey, $spell['id'], json_encode($payload, JSON_THROW_ON_ERROR)];
                    $report['planned'][] = $key;
                } catch (\InvalidArgumentException|\ValueError $e) { $report['errors'][] = (is_string($key) ? $key : '?').': '.$e->getMessage(); }
            }
            if ($apply && !$report['errors']) {
                foreach ($pending as $row) $this->db->executeStatement('INSERT INTO temporary_effect_definition (effect_key, version, spell_id, payload, enabled) VALUES (?, 1, ?, CAST(? AS jsonb), true)', $row);
                $report['applied'] = count($pending);
            }
            return $report;
        });
        if ($report['applied']) $this->catalogue->reset();
        return $report;
    }
}
