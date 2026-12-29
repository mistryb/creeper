<?php

namespace App\Mcp;

use App\Enums\DigestFrequency;
use App\Enums\RunStatus;
use App\Mcp\Portfolio\Metrics\Metric;
use App\Mcp\Portfolio\PortfolioDefinition;
use App\Mcp\Portfolio\Records\Field;
use App\Mcp\Portfolio\Records\RecordType;
use App\Models\Business;
use App\Models\Digest;
use App\Models\User;

/**
 * What Creeper shows on its portfolio MCP server. Everything else in
 * app/Mcp/Portfolio is shared code and knows nothing about Creeper.
 *
 * Competitors are left out on purpose. Which companies somebody watches is
 * their own business, and a competitor row belongs to one company: discovery
 * adds a company's whole list in one go, so even bare ids give the lists
 * away, and a list says who it was made for. Only how many a company has is
 * shown. Nothing here covers API keys, login codes or sample creeps either.
 */
class AppPortfolio extends PortfolioDefinition
{
    public function app(): array
    {
        return [
            'key' => 'creeper',
            'name' => 'Creeper',
            'url' => config('app.url'),
            'description' => 'Finds a company\'s competitors and emails its owner a regular digest of what they have been doing.',
        ];
    }

    /**
     * A digest is what people come to Creeper for, and one is only written
     * when an account, a company, a key and a competitor are all in place.
     */
    public function keyMetric(): string
    {
        return 'digests_written';
    }

    public function metrics(): array
    {
        return [
            Metric::count('users_total', 'Users', 'Every account that exists, as the admin panel counts them. Admins are included; the sign-up counts sent to web analytics leave them out.')
                ->snapshot(fn () => User::query(), 'created_at'),

            Metric::count('users_new', 'New users', 'Accounts created in the period that still exist. Admins are included.')
                ->sum(fn () => User::query(), 'created_at'),

            Metric::count('users_active', 'Active users', 'Accounts whose owner used the app in the period.')
                ->unavailable('not_tracked', 'Creeper does not record sign-ins or visits. Digests go out on a schedule, so they do not show that anybody was there.', 'distinct'),

            $this->revenue(),

            Metric::count('digests_written', 'Digests written', 'Digests created in the period that were written successfully, as the admin panel counts them. Scheduled digests and ones asked for by hand both count. Failed and unfinished ones do not, and neither do sample creeps from the landing page.')
                ->sum(fn () => Digest::query()->succeeded(), 'created_at'),
        ];
    }

    public function recordTypes(): array
    {
        return [$this->users(), $this->businesses(), $this->digests()];
    }

    /**
     * Only subscriptions are stored here, not what was paid or refunded, and
     * a price times a number of subscribers is an estimate rather than money
     * received.
     */
    private function revenue(): Metric
    {
        $revenue = Metric::money('revenue', 'Revenue', 'Money received for subscriptions, less refunds and lost disputes.', strtoupper((string) config('cashier.currency')));

        return config('billing.enabled')
            ? $revenue->unavailable('not_tracked', 'Payments are stored at the payment provider and not in this app.', 'sum')
            : $revenue->unavailable('not_applicable', 'This install does not charge for anything.', 'sum');
    }

    /**
     * Left out: the pending email, the retired password, remember token,
     * everything about billing (Stripe id, card, trial, comp), when the email
     * was verified, and which company is selected.
     */
    private function users(): RecordType
    {
        return new RecordType(
            key: 'user',
            name: 'Users',
            description: 'People with an account.',
            personal: true,
            defaultSort: '-created_at',
            query: fn () => User::query()->select(['id', 'name', 'email', 'created_at']),
            fields: [
                Field::string('name', 'Masked name.')->masked('name'),
                Field::string('email', 'Masked email address.')->masked('email'),
                Field::datetime('created_at', 'When they signed up.')->filterable()->sortable(),
            ],
        );
    }

    /**
     * The name is whatever the owner typed, often their own, and is shown to
     * nobody else in the app, so it is masked. Left out: the website and the
     * description, which say who it is, the API key it spends, and when its
     * next digest is due.
     */
    private function businesses(): RecordType
    {
        return new RecordType(
            key: 'business',
            name: 'Businesses',
            description: 'Companies that users get digests for.',
            personal: true,
            defaultSort: '-created_at',
            query: fn () => Business::query()
                ->select(['id', 'user_id', 'name', 'digest_frequency', 'last_digest_at', 'created_at'])
                ->withCount('competitors'),
            fields: [
                Field::string('name', 'Masked name.')->masked('name'),
                Field::reference('user_id', 'Id of the user record of its owner.'),
                Field::string('digest_frequency', 'How often its digest goes out.')
                    ->values(array_column(DigestFrequency::cases(), 'value'))
                    ->filterable(),
                Field::integer('competitors_count', 'How many competitors it follows. Which ones is private.'),
                Field::datetime('last_digest_at', 'When its last digest was sent.')->filterable(),
                Field::datetime('created_at', 'When it was set up.')->filterable()->sortable(),
            ],
        );
    }

    /**
     * Left out: the report, the error (it can quote the provider), the API
     * key, and the provider, model and tokens, which are the owner's own
     * account with somebody else.
     */
    private function digests(): RecordType
    {
        return new RecordType(
            key: 'digest',
            name: 'Digests',
            description: 'Digests of what a company\'s competitors have been doing. Never what they say.',
            personal: true,
            defaultSort: '-created_at',
            query: fn () => Digest::query()
                ->select(['id', 'business_id', 'status', 'period_start', 'period_end', 'sent_at', 'created_at']),
            fields: [
                Field::reference('business_id', 'Id of the business record it was written for.'),
                Field::string('status', 'How far it got.')
                    ->values(array_column(RunStatus::cases(), 'value'))
                    ->filterable(),
                Field::datetime('period_start', 'Start of the time it covers.'),
                Field::datetime('period_end', 'End of the time it covers.'),
                Field::datetime('sent_at', 'When it was emailed. Empty if it was not.')->filterable(),
                Field::datetime('created_at', 'When it was asked for or came due.')->filterable()->sortable(),
            ],
        );
    }
}
