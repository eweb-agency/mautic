<?php

declare(strict_types=1);

namespace MauticPlugin\EwebSaasBundle\Command;

use Mautic\UserBundle\Security\LocalLoginGate;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Opens the local login form for a short while when the identity provider is
 * down. Needs access to the server; no secret is printed or created. Opening
 * also clears the failed attempts, so that nobody starts out locked.
 */
#[AsCommand(
    name: 'mautic:saas:login:emergency',
    description: 'Open, close or show the temporary access to the local login form.',
)]
final class EmergencyLoginCommand extends Command
{
    public function __construct(
        private readonly LocalLoginGate $gate,
        #[Autowire(service: 'cache.rate_limiter')]
        private readonly CacheItemPoolInterface $attempts,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::OPTIONAL, 'open, close or status', 'status')
            ->addOption('minutes', null, InputOption::VALUE_REQUIRED, sprintf('How long to open, %d at most', LocalLoginGate::MAX_MINUTES), (string) LocalLoginGate::DEFAULT_MINUTES);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = $input->getArgument('action');
        if (!in_array($action, ['open', 'close', 'status'], true)) {
            $output->writeln('<error>Unknown action: use open, close or status.</error>');

            return Command::INVALID;
        }

        if ('open' === $action) {
            $minutes = (string) $input->getOption('minutes');
            if (!ctype_digit($minutes) || (int) $minutes < 1 || (int) $minutes > LocalLoginGate::MAX_MINUTES) {
                $output->writeln(sprintf('<error>--minutes must be between 1 and %d.</error>', LocalLoginGate::MAX_MINUTES));

                return Command::INVALID;
            }

            $this->attempts->clear();
            $this->gate->open((int) $minutes);
            $this->logger->warning('Emergency login opened.', ['minutes' => (int) $minutes]);
        } elseif ('close' === $action) {
            $this->gate->close();
            $this->logger->warning('Emergency login closed.');
        }

        $output->writeln(json_encode([
            'ssoOnly'     => $this->gate->isSsoOnly(),
            'open'        => $this->gate->isOpen(),
            'secondsLeft' => $this->gate->getSecondsLeft(),
        ], JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    }
}
