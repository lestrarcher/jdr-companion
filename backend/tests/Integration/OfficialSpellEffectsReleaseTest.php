<?php

declare(strict_types=1);
namespace App\Tests\Integration;

use App\Service\{OfficialSpellEffectsRelease, SpellEffect2014Importer, TemporaryEffectCatalogue};
use PHPUnit\Framework\TestCase;

/** Synthetic catalogue in a disposable schema. No player table is read or written. */
final class OfficialSpellEffectsReleaseTest extends TestCase
{
    private \App\Kernel $kernel;
    private \Doctrine\DBAL\Connection $db;
    private OfficialSpellEffectsRelease $release;
    private TemporaryEffectCatalogue $catalogue;
    private string $directory;

    protected function setUp(): void
    {
        $this->kernel = new \App\Kernel('test', true);
        $this->kernel->boot();
        $this->db = $this->kernel->getContainer()->get('doctrine')->getConnection();
        $this->db->beginTransaction();
        $schema = 'test_official_effects_'.bin2hex(random_bytes(6));
        $this->db->executeStatement('CREATE SCHEMA '.$schema);
        $this->db->executeStatement('SET LOCAL search_path TO '.$schema);
        $this->db->executeStatement("CREATE TABLE spell_definition (id serial PRIMARY KEY, import_key text UNIQUE NOT NULL, level int NOT NULL, duration text NOT NULL, concentration boolean NOT NULL, origin text DEFAULT 'OFFICIAL', edition text DEFAULT '2014', owner_id int, target_type text, multiple_targets boolean DEFAULT false, multiple_targets_progression text, multiple_targets_threshold int)");
        $this->db->executeStatement('CREATE TABLE temporary_effect_definition (id serial PRIMARY KEY, effect_key text NOT NULL, version int NOT NULL, spell_id int REFERENCES spell_definition, feature_id int, owner_id int, enabled boolean NOT NULL, payload jsonb NOT NULL, UNIQUE(effect_key,version))');
        $this->db->executeStatement('CREATE UNIQUE INDEX one_active_version ON temporary_effect_definition(effect_key) WHERE enabled=true');
        $this->directory = dirname(__DIR__, 2).'/data/reference';
        $audit = json_decode(file_get_contents($this->directory.'/dnd-2014-spell-effects-audit.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($audit['spells'] as $s) $this->db->executeStatement('INSERT INTO spell_definition(import_key, level, duration, concentration) VALUES (?, ?, ?, CAST(? AS boolean))', [$s['importKey'], $s['level'], $s['duration'], $s['concentration'] ? 'true' : 'false']);
        $this->catalogue = new TemporaryEffectCatalogue($this->db);
        $this->release = new OfficialSpellEffectsRelease($this->db, new SpellEffect2014Importer($this->db, $this->catalogue), $this->catalogue);
    }

    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) $this->db->rollBack();
        $this->db->close();
        $this->kernel->shutdown();
    }

    public function testFreshReleaseDryRunApplyAndIdempotence(): void
    {
        $before = $this->db->fetchAllAssociative('SELECT * FROM spell_definition ORDER BY id');
        $sequence = $this->db->fetchOne('SELECT last_value FROM temporary_effect_definition_id_seq');
        $dryRun = $this->release->run($this->directory);
        self::assertSame(160, $dryRun['spellDefinitions']);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM temporary_effect_definition'));
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT * FROM spell_definition ORDER BY id'));
        self::assertSame($sequence, $this->db->fetchOne('SELECT last_value FROM temporary_effect_definition_id_seq'));
        $applied = $this->release->run($this->directory, true);
        self::assertSame(160, $applied['activeDefinitions']);
        self::assertSame(230, (int)$this->db->fetchOne('SELECT count(*) FROM temporary_effect_definition'));
        $history = $this->db->fetchAllAssociative('SELECT * FROM temporary_effect_definition ORDER BY id');
        $again = $this->release->run($this->directory, true);
        self::assertSame([], $again['targetingUpdated']);
        foreach ($again['imports'] as $result) self::assertSame(0, $result['applied']);
        self::assertSame($history, $this->db->fetchAllAssociative('SELECT * FROM temporary_effect_definition ORDER BY id'));
        self::assertSame(2, $this->catalogue->forSpell('aidedd-2014:hate')->version);
        self::assertSame(5, $this->catalogue->forSpell('aidedd-2014:feuille-morte')->spellApplication['maximumTargets']);
        self::assertSame(11, $this->catalogue->forSpell('aidedd-2014:marche-sur-le-vent')->spellApplication['maximumTargets']);
        self::assertSame(12, $this->catalogue->forSpell('aidedd-2014:suggestion-de-groupe')->spellApplication['maximumTargets']);
        self::assertNull($this->catalogue->forSpell('aidedd-2014:aide'));
        self::assertNull($this->catalogue->forSpell('aidedd-2014:festin-des-heros'));
    }

    public function testExistingTargetConflictRollsBackWholeRelease(): void
    {
        $this->db->executeStatement("UPDATE spell_definition SET target_type='self' WHERE import_key='aidedd-2014:vol'");
        $before = $this->db->fetchAllAssociative('SELECT * FROM spell_definition ORDER BY id');
        try { $this->release->run($this->directory, true); self::fail('Conflict accepted'); }
        catch (\InvalidArgumentException $e) { self::assertStringContainsString('aidedd-2014:vol', $e->getMessage()); }
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT * FROM spell_definition ORDER BY id'));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM temporary_effect_definition'));
    }

    public function testReviewedMechanicsAndAuditCoverage(): void
    {
        $this->release->run($this->directory, true);
        $audit = json_decode(file_get_contents($this->directory.'/dnd-2014-spell-effects-audit.json'), true, 512, JSON_THROW_ON_ERROR)['spells'];
        self::assertCount(487, $audit);
        self::assertCount(487, array_unique(array_column($audit, 'importKey')));
        foreach ($audit as $s) {
            self::assertNotEmpty($s['reason']);
            $definition = $this->catalogue->forSpell($s['importKey']);
            if ($s['targeting'] !== null) self::assertSame($s['status'] === 'automated', $definition->modifiers !== [], $s['importKey']);
            elseif (!in_array($s['importKey'], ['aidedd-2014:aide','aidedd-2014:festin-des-heros'], true)) self::assertNull($definition, $s['importKey']);
        }
        $get = fn ($slug) => $this->catalogue->forSpell('aidedd-2014:'.$slug);
        self::assertSame(3, $get('grande-foulee')->modifiers[0]->value);
        self::assertSame('radiant', $get('ombre-d-egarement')->modifiers[0]->scope);
        self::assertCount(13, $get('invulnerabilite')->modifiers);
        self::assertCount(12, $get('mort-simulee')->modifiers);
        self::assertCount(12, $get('premonition')->modifiers);
        self::assertCount(11, $get('mot-de-pouvoir-douloureux')->modifiers);
        foreach (['peau-de-pierre','sacre-de-la-pierre','protection-contre-une-energie','bouclier-de-feu','amelioration-de-caracteristique','marche-sur-le-vent'] as $slug) self::assertSame([], $get($slug)->modifiers, 'Conditional/choice-dependent mechanics must not become unconditional: '.$slug);
    }
}
