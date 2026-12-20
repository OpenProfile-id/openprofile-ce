<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\ProfileVerification;
use App\Repository\ProfileVerificationRepository;
use App\Service\ProfileVerificationManager;
use App\Service\WebsiteVerification;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

#[AsCommand(name: 'app:verification:refresh', description: 'Clean up verification challenges and recheck website backlinks in batches.')]
final class RefreshVerificationCommand extends Command
{
    public function __construct(
        private readonly ProfileVerificationRepository $records,
        private readonly ProfileVerificationManager $proofs,
        private readonly WebsiteVerification $websites,
        private readonly EntityManagerInterface $em,
    ) { parent::__construct(); }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum websites per batch (1–500), oldest first.', '100');
        $this->addOption('all-due', null, InputOption::VALUE_NONE, 'Process all eligible batches instead of stopping after the first.');
        $this->addOption('cleanup-only', null, InputOption::VALUE_NONE, 'Remove old challenges without contacting any websites.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawLimit = $input->getOption('limit');
        if (!is_string($rawLimit) || !ctype_digit($rawLimit) || (int) $rawLimit < 1 || (int) $rawLimit > 500) {
            $output->writeln('<error>Use --limit with a number between 1 and 500.</error>');
            return Command::INVALID;
        }
        $cleaned = $this->proofs->cleanupChallenges();
        $output->writeln(sprintf('Removed %d expired or consumed verification challenges.', $cleaned));
        if ($input->getOption('cleanup-only')) return Command::SUCCESS;

        $renewed = $removed = $unavailable = 0;
        foreach ($this->dueWebsites((int) $rawLimit, $input->getOption('all-due')) as $record) {
            try {
                if ($record->getProfile()->isDeleted()) {
                    $this->proofs->revoke($record);
                    ++$removed;
                    continue;
                }
                $refreshed = $this->websites->check($record->getProfile(), $record->getSubject(), automatic: true);
                if ($refreshed->getId() !== $record->getId()) $this->proofs->revoke($record);
                ++$renewed;
            } catch (\InvalidArgumentException) {
                // A definite missing backlink is no longer evidence.
                $this->proofs->revoke($record);
                ++$removed;
            } catch (\RuntimeException|TransportExceptionInterface) {
                $record->markWebsiteRenewalFailed();
                $this->em->flush();
                ++$unavailable;
            }
        }
        $output->writeln(sprintf('Rechecked %d: %d renewed, %d removed, %d temporarily unavailable.', $renewed + $removed + $unavailable, $renewed, $removed, $unavailable));
        return $unavailable > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /** @return iterable<ProfileVerification> */
    private function dueWebsites(int $limit, bool $allDue): iterable
    {
        // Keep the cutoff fixed. Each attempt removes its row or advances updatedAt,
        // so the next batch starts at the front of the remaining queue, even on outages.
        $query = $this->records->createQueryBuilder('v')
            ->where('v.kind = :kind')->andWhere('v.status = :status')
            ->andWhere('v.updatedAt <= :before')
            ->setParameter('kind', 'website')->setParameter('status', 'verified')
            ->setParameter('before', new \DateTimeImmutable('-1 day'))
            ->orderBy('v.updatedAt', 'ASC')->addOrderBy('v.id', 'ASC')
            ->setMaxResults($limit)->getQuery();
        do {
            $batch = $query->getResult();
            yield from $batch;
            if (!$allDue || count($batch) < $limit) return;
            $this->em->clear();
        } while (true);
    }
}
