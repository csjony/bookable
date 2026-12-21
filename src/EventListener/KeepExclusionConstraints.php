<?php

declare(strict_types=1);

namespace App\EventListener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * The exclusion constraints that stop double bookings live in the migration, because Doctrine
 * can't describe them. This tells Doctrine's schema tools they are meant to be there, so
 * schema:validate stays clean and no future diff tries to drop them.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class KeepExclusionConstraints
{
    private const array NAMES = ['bookings_no_overlap', 'bookings_owner_no_overlap'];

    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        $schema = $args->getSchema();
        if (!$schema->hasTable('bookings')) {
            return;
        }
        $manager = $args->getEntityManager()->getConnection()->createSchemaManager();
        if (!$manager->tablesExist(['bookings'])) {
            return;
        }
        $live = $manager->introspectTable('bookings');
        $table = $schema->getTable('bookings');
        foreach (self::NAMES as $name) {
            if ($live->hasIndex($name) && !$table->hasIndex($name)) {
                $index = $live->getIndex($name);
                $table->addIndex($index->getColumns(), $name, $index->getFlags(), $index->getOptions());
            }
        }
    }
}
