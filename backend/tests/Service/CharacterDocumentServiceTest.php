<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Campaign;
use App\Entity\Character;
use App\Entity\CharacterDocument;
use App\Entity\Document;
use App\Entity\User;
use App\Service\CharacterDocumentService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class CharacterDocumentServiceTest extends TestCase
{
    private function character(Campaign $campaign): Character
    {
        $character = $this->createMock(Character::class);
        $character->method('getCampaign')->willReturn($campaign);
        return $character;
    }

    private function campaign(): Campaign
    {
        return new Campaign(new User(), 'test', 'Test');
    }

    private function manager(?CharacterDocument $assignment): EntityManagerInterface
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($assignment);
        $em->method('getRepository')->with(CharacterDocument::class)->willReturn($repository);
        return $em;
    }

    public function testNotebookIsAutomaticallyAssigned(): void
    {
        $character = $this->character($this->campaign());
        $em = $this->createMock(EntityManagerInterface::class);
        $persisted = [];
        $em->expects(self::exactly(2))->method('persist')->willReturnCallback(static function ($entity) use (&$persisted): void { $persisted[] = $entity; });
        $em->expects(self::once())->method('flush');
        $document = (new CharacterDocumentService($em))->createNotebook($character, 'Journal');
        self::assertSame($document, $persisted[0]);
        self::assertSame($character, $document->getCreatedByCharacter());
        self::assertSame($document, $persisted[1]->getDocument());
        self::assertSame($character, $persisted[1]->getCharacter());
        self::assertTrue($persisted[1]->canEdit());
    }

    public function testUnassignedDocumentCannotBeRead(): void
    {
        $campaign = $this->campaign();
        $this->expectException(AccessDeniedException::class);
        (new CharacterDocumentService($this->manager(null)))->requirePlayerAssignment($this->character($campaign), new Document($campaign, 'Secret', 'note'));
    }

    public function testReadOnlyAssignmentCannotBeEdited(): void
    {
        $campaign = $this->campaign();
        $character = $this->character($campaign);
        $document = new Document($campaign, 'Contrat', 'contract');
        $assignment = new CharacterDocument($document, $character);
        $em = $this->manager($assignment);
        $em->expects(self::never())->method('flush');
        $service = new CharacterDocumentService($em);
        self::assertSame($assignment, $service->requirePlayerAssignment($character, $document));
        $this->expectException(AccessDeniedException::class);
        $service->reviseForPlayer($character, $document, 'Autre', 'Texte');
    }

    public function testEditableAssignmentPreservesType(): void
    {
        $campaign = $this->campaign();
        $character = $this->character($campaign);
        $document = new Document($campaign, 'Contrat', 'contract');
        $service = new CharacterDocumentService($this->manager(new CharacterDocument($document, $character, true)));
        $service->reviseForPlayer($character, $document, 'Contrat signé', '**Signé**');
        self::assertSame('contract', $document->getType());
        self::assertSame('**Signé**', $document->getContent());
        $this->expectException(AccessDeniedException::class);
        $service->deleteNotebook($character, $document);
    }

    public function testCrossCampaignAssignmentIsDenied(): void
    {
        $campaign = $this->campaign();
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');
        $this->expectException(AccessDeniedException::class);
        (new CharacterDocumentService($em))->assign($campaign, new Document($campaign, 'Livre', 'book'), $this->character($this->campaign()));
    }

    public function testExistingAssignmentUpdatesPermission(): void
    {
        $campaign = $this->campaign();
        $character = $this->character($campaign);
        $document = new Document($campaign, 'Livre', 'book');
        $assignment = new CharacterDocument($document, $character);
        $em = $this->manager($assignment);
        $em->expects(self::never())->method('persist');
        self::assertSame($assignment, (new CharacterDocumentService($em))->assign($campaign, $document, $character, true));
        self::assertTrue($assignment->canEdit());
    }
}
