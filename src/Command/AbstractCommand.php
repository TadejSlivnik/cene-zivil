<?php

namespace App\Command;

use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * Automatically calculates memory usage, running duration and locks the command if another instance is running.
 *
 * Use function "executeCommand" instead of "execute". Set the name with #[AsCommand] or with setName() before
 * parent::__construct(): Symfony 7 ignores `protected static $defaultName`.
 *
 * An uncaught exception is logged as critical (in dev it is dumped with dd()) and leaves the lock held until the
 * process ends, so run these commands in a process of their own (see RunScheduledCommandHandler).
 */
abstract class AbstractCommand extends Command
{
    use LockableTrait;

    protected const LOG_SOURCE = 'command';

    /** @var ParameterBagInterface */
    protected $parameterBag;
    /** @var LoggerInterface */
    protected $logger;

    /** @var SymfonyStyle */
    protected $io;

    private int $startTime = 0;
    protected bool $isDev = false;
    protected bool $isProd = false;

    public function __construct(ParameterBagInterface $parameterBag, LoggerInterface $logger)
    {
        parent::__construct();
        $this->parameterBag = $parameterBag;
        $this->isDev = 'dev' === $parameterBag->get('kernel.environment');
        $this->isProd = 'prod' === $parameterBag->get('kernel.environment');
        $this->logger = $logger;
    }

    /**
     * Return self::SUCCESS or self::FAILURE.
     */
    abstract protected function executeCommand(InputInterface $input, OutputInterface $output): int;

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new SymfonyStyle($input, $output);

        if (!$this->lock()) {
            $this->io->warning('An instance of this command is already running. Terminating...');

            return Command::SUCCESS;
        }

        $this->startTime = time();

        try {
            $success = $this->executeCommand($input, $output);
        } catch (\Throwable $th) {
            $this->logger->critical($th->getMessage(), $th->getTrace());

            if ($this->isDev) {
                dd($th);
            }

            $this->io->error($this->getRunInfoMessage());

            return Command::FAILURE;
        }

        $this->release();

        switch ($success) {
            case self::SUCCESS:
                $this->io->success($this->getRunInfoMessage());
                break;
            case self::FAILURE:
                $this->io->error($this->getRunInfoMessage());
                break;
            default:
                throw new \Exception($this->getRunInfoMessage().". Invalid return value: \"$success\"...");
                break;
        }

        return $success;
    }

    private function getRunInfo()
    {
        return [
            'duration' => Helper::formatTime(time() - $this->startTime),
            'memory' => Helper::formatMemory(memory_get_peak_usage(true)),
        ];
    }

    private function getRunInfoMessage()
    {
        $runInfo = $this->getRunInfo();

        return implode(', ', [
            'Memory used: '.($runInfo['memory'] ?? 'null'),
            'Duration: '.($runInfo['duration'] ?? 'null'),
        ]);
    }
}
