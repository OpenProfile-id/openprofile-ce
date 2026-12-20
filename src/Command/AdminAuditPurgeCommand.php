<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\AdminAuditEntry;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:admin:purge-audit', description: 'Remove administrative audit records older than 90 days.')]
final class AdminAuditPurgeCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em) { parent::__construct(); }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = $this->em->createQuery('DELETE FROM '.AdminAuditEntry::class.' a WHERE a.createdAt < :cutoff')
            ->setParameter('cutoff', new \DateTimeImmutable('-90 days'))->execute();
        $output->writeln(sprintf('Removed %d expired audit records.', $count));
        return self::SUCCESS;
    }
}
