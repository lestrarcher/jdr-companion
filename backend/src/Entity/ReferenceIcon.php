<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Global, content-addressed image metadata. Files are managed by MediaStorageService. */
#[ORM\Entity]
#[ORM\Table(name: 'reference_icon')]
class ReferenceIcon
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\Column(length: 150)]
    private string $name;
    #[ORM\Column(length: 30)]
    private string $category;
    #[ORM\Column(length: 80, unique: true)]
    private string $filename;
    #[ORM\Column(length: 64, unique: true)]
    private string $sha256;

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getCategory(): string { return $this->category; }
    public function getFilename(): string { return $this->filename; }
}
