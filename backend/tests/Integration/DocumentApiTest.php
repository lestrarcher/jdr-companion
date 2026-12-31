<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\{Campaign, Character, CharacterSessionState, GameSession, User};
use App\Kernel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class DocumentApiTest extends TestCase
{
    private Kernel $kernel;
    private EntityManagerInterface $em;
    private \Doctrine\DBAL\Connection $db;
    private array $cookies = [];

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $this->em = $this->kernel->getContainer()->get('doctrine')->getManager();
        $this->db = $this->em->getConnection();
        self::assertStringContainsString('_test', (string) $this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        foreach ((new SchemaTool($this->em))->getCreateSchemaSql($this->em->getMetadataFactory()->getAllMetadata()) as $sql) {
            $sql = preg_replace('/^CREATE TABLE /', 'CREATE TEMP TABLE ', $sql);
            $sql = preg_replace('/^CREATE SEQUENCE /', 'CREATE TEMP SEQUENCE ', $sql);
            $this->db->executeStatement($sql);
        }
        foreach ($this->em->getMetadataFactory()->getAllMetadata() as $metadata) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid = to_regclass(?)', [$this->db->getDatabasePlatform()->quoteIdentifier($metadata->getTableName())]));
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            while ($this->db->isTransactionActive()) $this->db->rollBack();
        }
        if (isset($this->kernel)) $this->kernel->shutdown();
    }

    private function call(string $method, string $path, int $status, ?array $payload = null): array
    {
        $request = Request::create($path, $method, [], $this->cookies, [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR));
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);
        foreach ($response->headers->getCookies() as $cookie) $this->cookies[$cookie->getName()] = $cookie->getValue();
        self::assertSame($status, $response->getStatusCode(), substr((string) $response->getContent(), 0, 1000));
        return $status >= 400 || $status === Response::HTTP_NO_CONTENT ? [] : json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testDocumentLifecycleAndPermissions(): void
    {
        $owner = (new User())->setEmail('documents@example.invalid')->setPassword(password_hash('test-password', PASSWORD_BCRYPT));
        $outsider = (new User())->setEmail('outsider@example.invalid')->setPassword(password_hash('test-password', PASSWORD_BCRYPT));
        $campaign = new Campaign($owner, 'documents', 'Documents');
        $otherCampaign = new Campaign($outsider, 'other-documents', 'Other');
        $a = new Character($campaign, 'a', 'A', Character::TYPE_PLAYER);
        $b = new Character($campaign, 'b', 'B', Character::TYPE_PLAYER);
        $c = new Character($otherCampaign, 'c', 'C', Character::TYPE_PLAYER);
        $session = (new GameSession($campaign, 'session', 'Session'))->setStatus(GameSession::STATUS_LIVE);
        $otherSession = (new GameSession($otherCampaign, 'other-session', 'Other'))->setStatus(GameSession::STATUS_LIVE);
        $sa = new CharacterSessionState($session, $a);
        $sb = new CharacterSessionState($session, $b);
        $sc = new CharacterSessionState($otherSession, $c);
        foreach ([$owner,$outsider,$campaign,$otherCampaign,$a,$b,$c,$session,$otherSession,$sa,$sb,$sc] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $pa = '/public/characters/'.$sa->getAccessToken().'/documents';
        $pb = '/public/characters/'.$sb->getAccessToken().'/documents';
        $pc = '/public/characters/'.$sc->getAccessToken().'/documents';
        $mj = '/campaigns/'.$campaign->getId().'/documents';
        $otherMj = '/campaigns/'.$otherCampaign->getId().'/documents';
        $aid = $a->getId(); $bid = $b->getId(); $cid = $c->getId();
        $this->call('GET', '/public/characters/'.str_repeat('0',64).'/documents', 404);
        $note = $this->call('POST', $pa, 201, ['title'=>'Carnet','content'=>'# Secret']);
        $id = $note['id'];
        self::assertTrue($note['canEdit']); self::assertTrue($note['canDelete']);
        $list = $this->call('GET', $pa, 200);
        self::assertCount(1, $list); self::assertArrayNotHasKey('content', $list[0]);
        $this->call('GET', "$pb/$id", 404);
        $this->call('GET', "$pc/$id", 404);
        $this->call('PATCH', "$pb/$id", 404, ['content'=>'Intrusion']);
        self::assertSame('# Secret', $this->call('GET', "$pa/$id", 200)['content']);
        self::assertSame('Modifié', $this->call('PATCH', "$pa/$id", 200, ['content'=>'Modifié'])['content']);
        $this->call('DELETE', "$pa/$id", 204);
        $this->call('GET', "$pa/$id", 404);
        $this->call('POST', $pa, 422, ['title'=>'']);
        $this->call('POST', $pa, 422, ['title'=>'Interdit','type'=>'contract']);
        $this->call('POST', '/login', 200, ['email'=>'documents@example.invalid','password'=>'test-password']);
        $this->call('GET', $otherMj, 403);
        $book = $this->call('POST', $mj, 201, ['title'=>'Contrat','type'=>'contract','content'=>'Conditions']);
        $id = $book['id'];
        $this->call('PUT', "$mj/$id/assignments/$cid", 404, ['canEdit'=>true]);
        $this->call('PUT', "$mj/$id/assignments/$aid", 200, ['canEdit'=>false]);
        $this->call('PUT', "$mj/$id/assignments/$bid", 200, ['canEdit'=>true]);
        self::assertCount(2, $this->call('GET', "$mj/$id", 200)['assignments']);
        self::assertFalse($this->call('GET', "$pa/$id", 200)['canEdit']);
        $this->call('PATCH', "$pa/$id", 403, ['content'=>'Interdit']);
        $this->call('DELETE', "$pb/$id", 403);
        $this->call('PATCH', "$pb/$id", 200, ['content'=>'Commun']);
        self::assertSame('Commun', $this->call('GET', "$pa/$id", 200)['content']);
        $this->call('PUT', "$mj/$id/assignments/$aid", 200, ['canEdit'=>true]);
        self::assertCount(2, $this->call('GET', "$mj/$id", 200)['assignments']);
        $this->call('DELETE', "$mj/$id/assignments/$aid", 204);
        $this->call('GET', "$pa/$id", 404);
        $this->call('DELETE', "$mj/$id", 204);
        $this->call('GET', "$pb/$id", 404);
    }
}
