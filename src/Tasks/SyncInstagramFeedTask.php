<?php

namespace Kraftausdruck\InstagramFeed\Tasks;

use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputInterface;
use Kraftausdruck\InstagramFeed\Service\InstagramSyncService;

class SyncInstagramFeedTask extends BuildTask
{
    protected static string $commandName = 'instagram-sync';

    protected string $title = 'Sync Instagram Feed';

    protected static string $description = 'Fetches Instagram profile & posts and stores media files locally as Silverstripe assets. Use --purge to remove old posts and orphaned files.';

    public function getOptions(): array
    {
        return [
            new InputOption(
                'purge',
                null,
                InputOption::VALUE_NONE,
                'Remove InstaPost records and orphaned assets no longer present in the feed',
            ),
            new InputOption(
                'limit',
                null,
                InputOption::VALUE_REQUIRED,
                'Maximum number of posts to fetch from Instagram',
            ),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $purge = (bool) $input->getOption('purge');
        $limit = (int) ($input->getOption('limit') ?? 0);

        $output->writeln(sprintf(
            'Starting Instagram sync (limit: %s, purge: %s)...',
            $limit > 0 ? (string) $limit : 'auto',
            $purge ? 'yes' : 'no',
        ));

        $stats = InstagramSyncService::singleton()->sync($limit, $purge);

        $output->writeln(sprintf(
            'Posts created: %d, updated: %d | Files downloaded: %d, skipped (already local): %d',
            $stats['created'],
            $stats['updated'],
            $stats['downloaded_files'],
            $stats['skipped_files'],
        ));

        if ($purge) {
            $output->writeln(sprintf(
                'Purged posts: %d, orphaned files: %d',
                $stats['purged_posts'],
                $stats['purged_files'],
            ));
        }

        if (!empty($stats['errors'])) {
            foreach ($stats['errors'] as $error) {
                $output->writeln('<error>' . $error . '</error>');
            }

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
