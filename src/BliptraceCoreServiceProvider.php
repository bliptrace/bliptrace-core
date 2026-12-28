<?php

declare(strict_types=1);

namespace Bliptrace\Core;

use Bliptrace\Core\Actions\GrantCapability;
use Bliptrace\Core\Ai\AnthropicIssueExplainer;
use Bliptrace\Core\Alerting\AlertDispatcher;
use Bliptrace\Core\Apm\EloquentApmStore;
use Bliptrace\Core\Billing\ManualBillingProvider;
use Bliptrace\Core\Billing\StripeBillingProvider;
use Bliptrace\Core\Console\CheckDevicesCommand;
use Bliptrace\Core\Console\CheckHeartbeatsCommand;
use Bliptrace\Core\Console\CheckQuotasCommand;
use Bliptrace\Core\Console\MaintainLogsCommand;
use Bliptrace\Core\Console\MaintainOccurrencesCommand;
use Bliptrace\Core\Console\PurgeTrafficCommand;
use Bliptrace\Core\Console\RunUptimeChecksCommand;
use Bliptrace\Core\Console\WakeSnoozedIssuesCommand;
use Bliptrace\Core\Contracts\ApmStore;
use Bliptrace\Core\Contracts\BillingProvider;
use Bliptrace\Core\Contracts\EndpointResolver;
use Bliptrace\Core\Contracts\EntitlementGate;
use Bliptrace\Core\Contracts\Fingerprinter;
use Bliptrace\Core\Contracts\IssueExplainer;
use Bliptrace\Core\Contracts\IssueStore;
use Bliptrace\Core\Contracts\MetricStore;
use Bliptrace\Core\Contracts\Notifier;
use Bliptrace\Core\Contracts\OccurrenceCounter;
use Bliptrace\Core\Contracts\OccurrenceStore;
use Bliptrace\Core\Contracts\OccurrenceWriter;
use Bliptrace\Core\Contracts\ReportGenerator;
use Bliptrace\Core\Contracts\RumStore;
use Bliptrace\Core\Contracts\Scrubber;
use Bliptrace\Core\Contracts\SupportProvider;
use Bliptrace\Core\Contracts\TenantConnectionResolver;
use Bliptrace\Core\Endpoints\DefaultEndpointResolver;
use Bliptrace\Core\Entitlement\EloquentEntitlementGate;
use Bliptrace\Core\Fingerprinting\DefaultFingerprinter;
use Bliptrace\Core\Fingerprinting\NormalizerRegistry;
use Bliptrace\Core\Fingerprinting\Normalizers\GoNormalizer;
use Bliptrace\Core\Fingerprinting\Normalizers\JavascriptNormalizer;
use Bliptrace\Core\Fingerprinting\Normalizers\PhpNormalizer;
use Bliptrace\Core\Fingerprinting\Normalizers\PythonNormalizer;
use Bliptrace\Core\Isolation\DefaultTenantConnectionResolver;
use Bliptrace\Core\Metrics\EloquentMetricStore;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\Entitlement;
use Bliptrace\Core\Models\Issue;
use Bliptrace\Core\Models\Project;
use Bliptrace\Core\Notifications\ChannelNotifier;
use Bliptrace\Core\Notifications\Channels\DiscordChannel;
use Bliptrace\Core\Notifications\Channels\MailChannel;
use Bliptrace\Core\Notifications\Channels\PagerDutyChannel;
use Bliptrace\Core\Notifications\Channels\SlackChannel;
use Bliptrace\Core\Notifications\Channels\TeamsChannel;
use Bliptrace\Core\Notifications\Channels\TelegramChannel;
use Bliptrace\Core\Notifications\Channels\WebhookChannel;
use Bliptrace\Core\Observers\IssueTrackerObserver;
use Bliptrace\Core\Observers\ProjectObserver;
use Bliptrace\Core\Observers\QuotaSyncObserver;
use Bliptrace\Core\Privacy\PiiProtectionScrubber;
use Bliptrace\Core\Reporting\FilesystemReportGenerator;
use Bliptrace\Core\Rum\EloquentRumStore;
use Bliptrace\Core\Stores\EloquentIssueStore;
use Bliptrace\Core\Stores\PostgresOccurrenceStore;
use Bliptrace\Core\Support\G8DeskSupportProvider;
use Bliptrace\Core\Trackers\GitHubIssueTracker;
use Bliptrace\Core\Trackers\JiraIssueTracker;
use Bliptrace\Core\Trackers\LinearIssueTracker;
use Bliptrace\Core\Trackers\TrackerRegistry;
use Bliptrace\Core\Uptime\DnsHostResolver;
use Bliptrace\Core\Uptime\HostResolver;
use Illuminate\Console\Scheduling\Schedule;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class BliptraceCoreServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        // spatie/laravel-package-tools: config/bliptrace.php (tag bliptrace-config) +
        // auto-discovered, publishable, auto-run migrations from database/migrations.
        $package
            ->name('bliptrace')
            ->hasConfigFile()
            ->hasCommand(MaintainOccurrencesCommand::class)
            ->hasCommand(MaintainLogsCommand::class)
            ->hasCommand(PurgeTrafficCommand::class)
            ->hasCommand(WakeSnoozedIssuesCommand::class)
            ->hasCommand(CheckHeartbeatsCommand::class)
            ->hasCommand(CheckDevicesCommand::class)
            ->hasCommand(RunUptimeChecksCommand::class)
            ->hasCommand(CheckQuotasCommand::class)
            ->discoversMigrations();
    }

    public function packageRegistered(): void
    {
        $this->bindFingerprinter();
        $this->bindDriver(Scrubber::class, 'scrubber', fn () => new PiiProtectionScrubber);
        $this->bindDriver(IssueStore::class, 'issue_store', fn () => new EloquentIssueStore);
        $this->bindOccurrenceStore();
        $this->bindNotifier();
        $this->bindDriver(HostResolver::class, 'host_resolver', fn () => new DnsHostResolver);

        // P2 seams.
        $this->bindDriver(EntitlementGate::class, 'entitlement_gate', fn () => new EloquentEntitlementGate);
        $this->bindBillingProvider();
        $this->bindDriver(ApmStore::class, 'apm_store', fn () => new EloquentApmStore);
        $this->bindDriver(MetricStore::class, 'metric_store', fn () => new EloquentMetricStore);
        $this->bindDriver(RumStore::class, 'rum_store', fn () => new EloquentRumStore);
        $this->bindDriver(TenantConnectionResolver::class, 'tenant_connection_resolver', fn () => new DefaultTenantConnectionResolver);
        $this->bindDriver(EndpointResolver::class, 'endpoint_resolver', fn () => new DefaultEndpointResolver);
        $this->bindDriver(ReportGenerator::class, 'report_generator', fn () => new FilesystemReportGenerator);
        $this->bindDriver(
            SupportProvider::class,
            'support_provider',
            fn () => G8DeskSupportProvider::fromConfig((array) config('bliptrace.g8desk', [])),
        );

        // AI explanations. Tests bind ArrayIssueExplainer.
        $this->bindDriver(IssueExplainer::class, 'issue_explainer', fn () => AnthropicIssueExplainer::fromConfig((array) config('bliptrace.ai', [])));

        // Issue tracker sync (GitHub Issues, Jira Cloud, Linear). Tests bind a TrackerRegistry
        // of ArrayIssueTracker instead.
        $this->bindDriver(TrackerRegistry::class, 'tracker_registry', fn () => new TrackerRegistry([
            'github' => new GitHubIssueTracker((string) config('bliptrace.trackers.github_api_url', 'https://api.github.com')),
            'jira' => new JiraIssueTracker,
            'linear' => new LinearIssueTracker((string) config('bliptrace.trackers.linear_api_url', 'https://api.linear.app/graphql')),
        ]));

        $this->app->singleton(
            AlertDispatcher::class,
            fn ($app) => new AlertDispatcher(
                $app->make(Notifier::class),
                ($store = $app->make(OccurrenceStore::class)) instanceof OccurrenceCounter ? $store : null,
                $app->make('cache.store'),
            ),
        );
    }

    public function packageBooted(): void
    {
        Project::observe(ProjectObserver::class);
        Account::observe(QuotaSyncObserver::class);
        Entitlement::observe(QuotaSyncObserver::class);
        Issue::observe(IssueTrackerObserver::class);

        // Occurrence partitions + retention, daily, wherever the host app runs its scheduler.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('bliptrace:occurrences:maintain')->daily()->withoutOverlapping();
            $schedule->command('bliptrace:logs:maintain')->daily()->withoutOverlapping();
            $schedule->command('bliptrace:traffic:purge')->daily()->withoutOverlapping();
            // Snoozed issues reopen within a minute of their time or threshold.
            $schedule->command('bliptrace:issues:wake')->everyMinute()->withoutOverlapping();
            // Missed cron jobs go down (and alert) within a minute of their grace ending.
            $schedule->command('bliptrace:heartbeats:check')->everyMinute()->withoutOverlapping();
            $schedule->command('bliptrace:devices:check')->everyMinute()->withoutOverlapping();
            // HTTP uptime checks that are due; a slow sweep never overlaps the next.
            $schedule->command('bliptrace:uptime:check')->everyMinute()->withoutOverlapping();
            // Effective quotas for the ingest API + 80 % / 100 % warnings to owners.
            $schedule->command('bliptrace:quotas:check')->hourly()->withoutOverlapping();
        });

        // Ensure migrations load for consumers and tests (not just publishable).
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    /**
     * Bind a contract to its configured driver class, or a default factory.
     *
     * @param  callable():object  $default
     */
    private function bindDriver(string $contract, string $configKey, callable $default): void
    {
        $this->app->singleton($contract, function ($app) use ($configKey, $default) {
            $class = config("bliptrace.drivers.{$configKey}");

            return $class ? $app->make($class) : $default();
        });
    }

    private function bindFingerprinter(): void
    {
        $this->app->singleton(NormalizerRegistry::class, fn () => new NormalizerRegistry([
            new PhpNormalizer,
            new JavascriptNormalizer,
            new PythonNormalizer,
            new GoNormalizer,
        ]));

        $this->bindDriver(
            Fingerprinter::class,
            'fingerprinter',
            fn () => new DefaultFingerprinter($this->app->make(NormalizerRegistry::class)),
        );
    }

    private function bindBillingProvider(): void
    {
        // Stripe driver is built from config (secret, prices, webhook secret) like
        // the occurrence store / support provider — autowiring can't supply those.
        $this->app->singleton(
            StripeBillingProvider::class,
            fn ($app) => StripeBillingProvider::fromConfig(
                (array) config('bliptrace.billing', []),
                $app->make(GrantCapability::class),
            ),
        );

        // config('bliptrace.drivers.billing_provider') resolves to StripeBillingProvider::class
        // when BLIPTRACE_BILLING_DRIVER=stripe; otherwise the manual (admin unlock) default.
        $this->bindDriver(BillingProvider::class, 'billing_provider', fn () => new ManualBillingProvider);
    }

    private function bindOccurrenceStore(): void
    {
        $this->bindDriver(OccurrenceStore::class, 'occurrence_store', fn () => new PostgresOccurrenceStore);
        $this->app->alias(OccurrenceStore::class, OccurrenceWriter::class);
    }

    private function bindNotifier(): void
    {
        $this->bindDriver(Notifier::class, 'notifier', fn () => new ChannelNotifier([
            'mail' => new MailChannel,
            'slack' => new SlackChannel,
            'telegram' => new TelegramChannel,
            'webhook' => new WebhookChannel,
            'discord' => new DiscordChannel,
            'teams' => new TeamsChannel,
            'pagerduty' => new PagerDutyChannel,
        ]));
    }
}
