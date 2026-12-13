<?php

namespace Kanboard\Plugin\Footfall\Console;

use Pimple\Container;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class MaintainCommand extends Command
{
    public function __construct(private readonly Container $container)
    {
        parent::__construct('footfall:maintain');
    }

    protected function configure(): void
    {
        $this->setDescription(t('Roll up analytics and check the country database'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->container['footfallMaintenance']->run(time() + 50);
        $output->writeln($result['summary']);

        return $result['status'] === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
