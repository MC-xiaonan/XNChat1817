<?php

namespace XN\Chat\Console;

use Flarum\Console\AbstractCommand;
use XN\Chat\ChatStore;

final class CleanupCommand extends AbstractCommand
{
    public function __construct(private ChatStore $store)
    {
        parent::__construct();
    }

    protected function configure()
    {
        $this->setName('xn-chat:cleanup')->setDescription('Delete expired XN Chat ciphertext deliveries and stale rate buckets');
    }

    protected function fire(): int
    {
        $count = $this->store->cleanup();
        $this->output->writeln('Deleted '.$count.' expired encrypted deliveries.');
        return 0;
    }
}
