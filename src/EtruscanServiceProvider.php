<?php

declare(strict_types=1);

namespace WellDigit\Etruscan;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use WellDigit\Etruscan\Commands\EtruscanApproveCommand;
use WellDigit\Etruscan\Commands\EtruscanCheckCommand;
use WellDigit\Etruscan\Commands\EtruscanNewCommand;
use WellDigit\Etruscan\Commands\EtruscanRejectCommand;
use WellDigit\Etruscan\Commands\EtruscanReviewCommand;
use WellDigit\Etruscan\Commands\EtruscanUpgradeCommand;
use WellDigit\Etruscan\Commands\EtruscanVerifyCommand;

final class EtruscanServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('etruscan')
            ->hasConfigFile()
            ->hasCommands(
                EtruscanNewCommand::class,
                EtruscanCheckCommand::class,
                EtruscanReviewCommand::class,
                EtruscanVerifyCommand::class,
                EtruscanApproveCommand::class,
                EtruscanRejectCommand::class,
                EtruscanUpgradeCommand::class,
            );
    }
}
