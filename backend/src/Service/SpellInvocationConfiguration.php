<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\{AccessDeniedHttpException, ConflictHttpException, NotFoundHttpException, UnprocessableEntityHttpException};

/** Isolated from generic spell updates: a catalogue PATCH cannot accidentally erase a rule. */
final readonly class SpellInvocationConfiguration
{
    public function __construct(private Connection $db, private SpellCatalogue $catalogue) {}

    public function editor(int $spellId, User $user, bool $official): array
    {
        $spell = $this->catalogue->get($spellId,$user,$official);
        $row = $this->row($spellId,$user);
        return $this->view($row,$spell['editable']);
    }

    public function save(int $spellId, User $user, bool $official, array $payload): array
    {
        if (array_diff(array_keys($payload),['expectedFingerprint','rule']) || !array_key_exists('rule',$payload)
            || !is_string($payload['expectedFingerprint'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/',$payload['expectedFingerprint'])
            || ($payload['rule'] !== null && !is_array($payload['rule']))) {
            throw new UnprocessableEntityHttpException('Commande de règle invalide.');
        }
        return $this->db->transactional(function () use ($spellId,$user,$official,$payload): array {
            // Same lock order as the spell catalogue editor.
            $this->db->executeStatement('LOCK TABLE spell_definition IN ROW EXCLUSIVE MODE');
            $row = $this->row($spellId,$user,true);
            $spell = $this->catalogue->get($spellId,$user,$official);
            if (!$spell['editable'] || ($row['origin']==='OFFICIAL') !== $official) throw new AccessDeniedHttpException('Édition de cette règle interdite.');
            if ($this->fingerprint($row) !== $payload['expectedFingerprint']) throw new ConflictHttpException('La règle ou le sort a changé. Rechargez la configuration.');
            $normalized = $payload['rule'] === null ? null : SpellInvocationRule::normalize($payload['rule'],(int)$row['level'],$this->concentration($row));
            $this->db->update('spell_definition',['invocation_rule'=>$normalized === null ? null : json_encode($normalized,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)],['id'=>$spellId]);
            return $this->view($this->row($spellId,$user),true);
        });
    }

    /** Caller must first verify the character's actual spell source via the spell directory. */
    public function forCaster(int $spellId, User $owner, bool $lock=false): array
    {
        $row = $this->row($spellId,$owner,false,$lock);
        $view = $this->view($row,false);
        if ($view['invalid']) throw new UnprocessableEntityHttpException('La règle d’invocation du sort doit être corrigée par le MJ.');
        return $view;
    }

    private function row(int $id, User $owner, bool $lock=false, bool $share=false): array
    {
        $row = $this->db->fetchAssociative(
            "SELECT id,name,level,concentration,origin,invocation_rule FROM spell_definition WHERE id=? AND ((origin='OFFICIAL' AND owner_id IS NULL) OR (origin='CUSTOM' AND owner_id=?))".($lock?' FOR UPDATE':($share?' FOR SHARE':'')),
            [$id,$owner->getId()],
        );
        if (!$row) throw new NotFoundHttpException('Sort indisponible.');
        return $row;
    }

    private function view(array $row,bool $editable): array
    {
        $rule = null; $invalid = false;
        if ($row['invocation_rule'] !== null) {
            try {
                $decoded = json_decode($row['invocation_rule'],true,512,JSON_THROW_ON_ERROR);
                if (!is_array($decoded)) throw new \UnexpectedValueException();
                $rule = SpellInvocationRule::normalize($decoded,(int)$row['level'],$this->concentration($row));
            } catch (\JsonException|\UnexpectedValueException|UnprocessableEntityHttpException) {
                $invalid = true;
            }
        }
        return ['spellId'=>(int)$row['id'],'name'=>$row['name'],'baseLevel'=>(int)$row['level'],'concentration'=>$this->concentration($row),
            'editable'=>$editable,'fingerprint'=>$this->fingerprint($row),'rule'=>$rule,'invalid'=>$invalid];
    }

    private function concentration(array $row): bool { return filter_var($row['concentration'],FILTER_VALIDATE_BOOL); }
    private function fingerprint(array $row): string
    {
        return hash('sha256',json_encode([(int)$row['id'],(int)$row['level'],$this->concentration($row),$row['invocation_rule']],JSON_THROW_ON_ERROR));
    }
}
