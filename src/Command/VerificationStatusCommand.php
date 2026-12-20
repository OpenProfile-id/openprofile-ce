<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\VerificationProviderConfig;
use App\Service\VerificationDnsHttps;
use App\Service\VerificationDnsResolver;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:verification:status', description: 'Show connection configuration and exact callback URLs without printing secrets or contacting providers.')]
final class VerificationStatusCommand extends Command
{
    public function __construct(private readonly VerificationProviderConfig $providers, private readonly VerificationDnsResolver $dns) { parent::__construct(); }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('OpenProfile verification configuration');
        $rows = [];
        foreach ($this->providers->status() as $provider => $status) {
            try { $callback = $this->providers->callbackUrl($provider); }
            catch (\InvalidArgumentException) { $callback = 'Set a valid HTTPS APP_BASE_URL first.'; }
            $label = match ($provider) { 'github' => 'GitHub', 'linkedin' => 'LinkedIn', 'orcid' => 'ORCID' };
            $rows[] = [$label, $status['available'] ? 'Configured locally' : 'Not configured', $callback];
        }
        $io->table(['Connection', 'Configuration', 'Callback URL'], $rows);
        $io->text('Client IDs and secrets are deliberately omitted. This command checks local settings only; provider approval and credential acceptance are checked when connecting.');
        $io->table(['Runtime requirement', 'Available'], [
            ['OpenSSL (LinkedIn signatures)', extension_loaded('openssl') ? 'Yes' : 'No'],
            ['DOM (website HTML)', extension_loaded('dom') ? 'Yes' : 'No'],
            ['Native DNS function', function_exists('dns_get_record') ? 'Yes' : 'No'],
        ]);
        $io->text('Website verification needs no provider credentials. Website hostname transport: '.$this->dns->transport().'.');
        if ($this->dns->transport() !== 'native') $io->text('Public DNS over HTTPS: '.VerificationDnsHttps::ENDPOINT.' (bootstrap '.VerificationDnsHttps::BOOTSTRAP_ADDRESS.'). Only public query names and record types are sent.');
        $io->text('Weekly website checks: php bin/console app:verification:refresh --all-due --limit=100');
        $io->text('Challenge cleanup on other days: php bin/console app:verification:refresh --cleanup-only');
        $io->text('See docs/SELF-HOSTING.md for provider setup and scheduled checks.');
        return Command::SUCCESS;
    }
}
