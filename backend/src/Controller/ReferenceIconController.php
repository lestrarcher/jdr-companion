<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\MediaStorageService;
use App\Service\ReferenceIconLibrary;
use App\Service\SpellCatalogue;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{BinaryFileResponse, JsonResponse, Request};
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Routing\Attribute\Route;

final class ReferenceIconController extends AbstractController
{
    #[Route('/reference/icons', methods: ['GET'])]
    public function list(Request $request, Connection $db): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_USER');
        $q = mb_substr(trim($request->query->getString('q')), 0, 150);
        $category = $request->query->getString('category');
        if ($category !== '' && !in_array($category, ReferenceIconLibrary::CATEGORIES, true)) return $this->json(['message'=>'Catégorie invalide.'], 422);
        $page = max(1, min(1000000, $request->query->getInt('page', 1)));
        // An icon already classified as a spell/feature can also be used for a common action.
        // Show it in Actions without duplicating it or moving it out of its original category.
        $filter = "(:q = '' OR strpos(lower(name), lower(:q)) > 0) AND (:category = '' OR category = :category OR (:category = 'action' AND EXISTS (SELECT 1 FROM common_action_icon a WHERE a.icon_id = reference_icon.id)))";
        $params = ['q'=>$q, 'category'=>$category];
        $rows = $db->fetchAllAssociative("SELECT * FROM reference_icon WHERE ".$filter." ORDER BY name, id LIMIT 61 OFFSET ".(($page - 1) * 60), $params);
        $total = (int)$db->fetchOne("SELECT COUNT(*) FROM reference_icon WHERE ".$filter, $params);
        return $this->json(['items'=>array_map(ReferenceIconLibrary::serialize(...), array_slice($rows, 0, 60)), 'hasMore'=>count($rows)>60, 'page'=>$page, 'pageSize'=>60, 'total'=>$total, 'canUpload'=>true, 'canManage'=>$this->isGranted(SpellCatalogue::ADMIN_ROLE)]);
    }

    #[Route('/reference/icons/{id}', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function update(int $id, Request $request, Connection $db): JsonResponse
    {
        $this->denyAccessUnlessGranted(SpellCatalogue::ADMIN_ROLE);
        $data = $request->toArray();
        if (array_diff(array_keys($data), ['name', 'category']) || !is_string($data['name'] ?? null) || !is_string($data['category'] ?? null)) return $this->json(['message'=>'Nom et catégorie requis.'], 422);
        $name = trim($data['name']);
        if ($name === '' || mb_strlen($name)>150 || str_contains($name, "\0") || !in_array($data['category'], ReferenceIconLibrary::CATEGORIES, true)) return $this->json(['message'=>'Nom ou catégorie invalide.'], 422);
        $row = $db->fetchAssociative('UPDATE reference_icon SET name=?, category=? WHERE id=? RETURNING *', [$name, $data['category'], $id]);
        if (!$row) throw $this->createNotFoundException();
        return $this->json(['item'=>ReferenceIconLibrary::serialize($row)]);
    }

    #[Route('/reference/icons/{id}/usages', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function usages(int $id, Connection $db, ReferenceIconLibrary $icons): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_USER');
        $actor = $this->getUser();
        if (!$actor instanceof User) throw $this->createAccessDeniedException();
        $row = $db->fetchAssociative('SELECT * FROM reference_icon WHERE id=?', [$id]);
        if (!$row) throw $this->createNotFoundException();
        return $this->json(['item'=>ReferenceIconLibrary::serialize($row)] + $icons->usages($id, $actor));
    }
    #[Route('/reference/icons', methods: ['POST'])]
    public function upload(Request $request, Connection $db, MediaStorageService $storage): JsonResponse
    {
        // Authenticated accounts manage custom references; the library is shared by GMs.
        $this->denyAccessUnlessGranted('ROLE_USER');
        $name = trim($request->request->getString('name'));
        $category = $request->request->getString('category');
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile || $name === '' || mb_strlen($name)>150 || str_contains($name, "\0") || !in_array($category, ReferenceIconLibrary::CATEGORIES, true)) return $this->json(['message'=>'Nom, catégorie ou fichier invalide.'],422);
        try { $filename = $storage->storeIcon($file); }
        catch (\InvalidArgumentException $e) { return $this->json(['message'=>$e->getMessage()],422); }
        $hash = explode('.', $filename)[0];
        $row = $db->fetchAssociative('INSERT INTO reference_icon (name,category,filename,sha256) VALUES (?,?,?,?) ON CONFLICT (sha256) DO NOTHING RETURNING *', [$name,$category,$filename,$hash]);
        $created = $row !== false;
        if (!$created) $row = $db->fetchAssociative('SELECT * FROM reference_icon WHERE sha256 = ?', [$hash]);
        return $this->json(['item'=>ReferenceIconLibrary::serialize($row), 'duplicate'=>!$created], $created ? 201 : 200);
    }
    #[Route('/reference/icons/{id}', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function delete(int $id, Connection $db): JsonResponse
    {
        $this->denyAccessUnlessGranted(SpellCatalogue::ADMIN_ROLE);
        try {
            if ($db->executeStatement('DELETE FROM reference_icon WHERE id = ?', [$id]) === 0) throw $this->createNotFoundException();
        } catch (ForeignKeyConstraintViolationException) {
            return $this->json(['message' => 'Cette image est encore référencée par un sort, une capacité, un don, une action ou un effet.'], 409);
        }
        // Retain the file: concurrent imports may already reuse its content hash.
        return $this->json(['deleted' => true]);
    }
    #[Route('/reference/icons/image/{filename}', methods: ['GET'])]
    public function image(string $filename, Connection $db, MediaStorageService $storage): BinaryFileResponse
    {
        if (!preg_match('/^[a-f0-9]{64}\.(png|webp|jpg)$/D', $filename) || !$db->fetchOne('SELECT 1 FROM reference_icon WHERE filename = ?', [$filename])) throw $this->createNotFoundException();
        $path = $storage->iconPath($filename);
        if (!is_file($path) || is_link($path)) throw $this->createNotFoundException();
        $response = new BinaryFileResponse($path);
        $response->headers->set('X-Content-Type-Options','nosniff');
        $response->setPrivate();
        return $response;
    }
}
