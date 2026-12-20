<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Profile;
use App\Entity\SiteSettings;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;

#[AsEntityListener(event: Events::postPersist, method: 'change', entity: Profile::class)]
#[AsEntityListener(event: Events::postUpdate, method: 'change', entity: Profile::class)]
#[AsEntityListener(event: Events::postRemove, method: 'change', entity: Profile::class)]
final class SitemapRevisionListener
{
    public function change(Profile $profile, PostPersistEventArgs|PostUpdateEventArgs|PostRemoveEventArgs $event): void
    {
        $em = $event->getObjectManager();
        if ($event instanceof PostPersistEventArgs && (!$profile->isPublished() || !$profile->isSitemapOptIn())) return;
        if ($event instanceof PostUpdateEventArgs) {
            $changes = $em->getUnitOfWork()->getEntityChangeSet($profile);
            if (!array_intersect(['publishedData', 'publishedAt', 'sitemapOptIn', 'handle', 'deletedAt'], array_keys($changes))) return;
        }

        // This write participates in the profile transaction. Readers never
        // see an invalidation before commit, and a rollback keeps the old key.
        $em->getConnection()->update('site_settings', [
            'sitemap_revision' => bin2hex(random_bytes(16)),
        ], ['id' => SiteSettings::ID]);
    }
}
