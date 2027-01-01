<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101020000 extends AbstractMigration
{
    public function getDescription(): string { return 'Bind existing pact books to default builds without moving inventory or inscriptions.'; }
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
DO $$ BEGIN
 IF EXISTS (SELECT 1 FROM character_magic_item i
 LEFT JOIN character c ON c.id=i.pact_owner_id
 LEFT JOIN character_build b ON b.id=c.default_build_id
 LEFT JOIN character_feature_choice q ON q.key=i.pact_choice_key
 LEFT JOIN feature_choice_option o ON o.key=q.option_key
 LEFT JOIN character_feature_definition f ON f.id=o.feature_id
 WHERE (i.pact_owner_id IS NOT NULL OR i.pact_choice_key IS NOT NULL)
 AND (b.id IS NULL OR b.character_id<>c.id OR q.key IS NULL OR q.character_id<>c.id
 OR q.build_id IS DISTINCT FROM b.id OR f.slug IS DISTINCT FROM 'pact-of-the-tome' OR i.quantity<>1))
 THEN RAISE EXCEPTION 'Ambiguous or foreign pact book provenance'; END IF;
END $$
SQL);
        $this->addSql('ALTER TABLE character_magic_item ADD pact_build_id INT DEFAULT NULL');
        $this->addSql('UPDATE character_magic_item i SET pact_build_id=c.default_build_id FROM character c WHERE c.id=i.pact_owner_id');
        $this->addSql('DROP INDEX uniq_pact_tome_owner');
        $this->addSql('CREATE UNIQUE INDEX uniq_pact_tome_build ON character_magic_item(pact_build_id)');
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS uniq_build_character ON character_build(id,character_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_pact_choice_scope ON character_feature_choice(key,build_id,character_id)');
        $this->addSql('ALTER TABLE character_magic_item ADD CONSTRAINT fk_pact_build_owner FOREIGN KEY(pact_build_id,pact_owner_id) REFERENCES character_build(id,character_id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE character_magic_item ADD CONSTRAINT fk_pact_choice_scope FOREIGN KEY(pact_choice_key,pact_build_id,pact_owner_id) REFERENCES character_feature_choice(key,build_id,character_id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE character_magic_item ADD CONSTRAINT chk_pact_build CHECK ((pact_build_id IS NULL AND pact_owner_id IS NULL AND pact_choice_key IS NULL) OR (pact_build_id IS NOT NULL AND pact_owner_id IS NOT NULL AND pact_choice_key IS NOT NULL AND quantity=1))');
    }
    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Preserve independent pact bindings and physical books.'); }
}
