<?php

declare(strict_types=1);

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);
        // Compute once per container build. Production requests do no asset I/O.
        $versions = [];
        foreach (['css', 'js', 'woff', 'woff2'] as $extension) {
            foreach (glob($this->getProjectDir().'/public/assets/*.'.$extension) as $file) {
                $container->addResource(new FileResource($file));
                $versions['assets/'.basename($file)] = substr(hash_file('sha256', $file), 0, 16);
            }
        }
        // The script passes its version on to the stylesheet inside the widget.
        $versions['assets/profile-card.js'] = substr(hash('sha256',
            $versions['assets/profile-card.js'].$versions['assets/sharing-widget.css']
        ), 0, 16);
        $container->setParameter('app.asset_versions', $versions);
    }
}
