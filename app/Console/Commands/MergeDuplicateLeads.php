<?php

namespace App\Console\Commands;

use App\Services\LeadMerger;
use Illuminate\Console\Command;

class MergeDuplicateLeads extends Command
{
    protected $signature = 'leads:merge-duplicates {--dry-run : List the groups without changing anything}';

    protected $description = 'Fold leads that share a mobile number into the oldest one, moving all their work across';

    public function handle(LeadMerger $merger): int
    {
        $groups = $merger->duplicateGroups();

        $this->info($groups->count() . ' mobile number(s) with more than one lead.');

        if ($this->option('dry-run')) {
            foreach ($groups as $ids) {
                $this->line('  keep #' . array_shift($ids) . ' <- ' . implode(', ', array_map(fn ($id) => "#{$id}", $ids)));
            }

            return self::SUCCESS;
        }

        $merged = $merger->mergeAll(fn (int $keep, int $dup) => $this->line("  #{$dup} -> #{$keep}"));

        $this->info("{$merged} duplicate lead(s) merged.");

        return self::SUCCESS;
    }
}
