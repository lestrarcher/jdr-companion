<?php
declare(strict_types=1);
namespace App\Enum;

enum StartingEquipmentEntryType: string
{
    case Item = 'item';
    case ItemChoice = 'item-choice';
    case CatalogueChoice = 'catalogue-choice';
    case Pack = 'pack';
    case Currency = 'currency';
}
