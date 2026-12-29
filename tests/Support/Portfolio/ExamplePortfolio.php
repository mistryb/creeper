<?php

namespace Tests\Support\Portfolio;

use App\Mcp\Portfolio\Metrics\Metric;
use App\Mcp\Portfolio\PortfolioDefinition;
use App\Mcp\Portfolio\Records\Field;
use App\Mcp\Portfolio\Records\RecordType;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A made-up app with its own tables, so the shared server can be tested the
 * same way in every app.
 */
class ExamplePortfolio extends PortfolioDefinition
{
    public const TABLES = ['example_people', 'example_payments', 'example_refunds', 'example_visits', 'example_usage', 'example_bills', 'example_articles'];

    public static function createTables(): void
    {
        self::dropTables();

        Schema::create('example_people', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->text('bio')->nullable();
            $table->string('plan')->default('free');
            $table->string('secret')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        foreach (['example_payments' => 'paid_at', 'example_refunds' => 'refunded_at'] as $name => $at) {
            Schema::create($name, function (Blueprint $table) use ($at) {
                $table->id();
                $table->bigInteger('amount');
                $table->string('currency')->nullable();
                $table->timestamp($at)->nullable();
            });
        }

        Schema::create('example_visits', function (Blueprint $table) {
            $table->id();
            $table->integer('person_id');
            $table->timestamp('visited_at')->nullable();
        });

        Schema::create('example_usage', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('units');
            $table->timestamp('used_at')->nullable();
        });

        Schema::create('example_bills', function (Blueprint $table) {
            $table->id();
            $table->decimal('total', 10, 2);
            $table->string('currency')->nullable();
            $table->date('billed_on');
        });

        Schema::create('example_articles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('title');
            $table->longText('body')->nullable();
            $table->longText('tags')->nullable();
            $table->string('url', 2000)->nullable();
            $table->integer('views')->default(0);
            $table->decimal('score', 8, 2)->nullable();
            $table->boolean('is_live')->default(true);
            $table->date('published_on')->nullable();
            $table->string('internal_note')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public static function dropTables(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }

    public function app(): array
    {
        return ['key' => 'example-app', 'name' => 'Example App', 'url' => 'https://example.com', 'description' => 'A made-up app.'];
    }

    public function keyMetric(): string
    {
        return 'paying_now';
    }

    public function metrics(): array
    {
        $people = fn () => DB::table('example_people');

        return [
            Metric::count('users_total', 'Users', 'Rows in example_people.')->snapshot($people, 'created_at'),
            Metric::count('users_new', 'New users', 'People created in the period.')->sum($people, 'created_at'),
            Metric::count('users_active', 'Active users', 'People whose last_seen_at is in the period.')
                ->distinct($people, 'last_seen_at', 'id', currentOnly: true),
            Metric::money('revenue', 'Revenue', 'Payments less refunds.', 'USD')
                ->sum(fn () => DB::table('example_payments'), 'paid_at', 'amount', 'currency')
                ->sum(fn () => DB::table('example_refunds'), 'refunded_at', 'amount', 'currency', sign: -1),
            Metric::count('visitors', 'Visitors', 'Different people who visited.')
                ->distinct(fn () => DB::table('example_visits'), 'visited_at', 'person_id')
                ->availableFrom('2026-01-10'),
            Metric::money('usage', 'Usage', 'Stored in hundredths of a cent.', 'USD', 100)
                ->sum(fn () => DB::table('example_usage'), 'used_at', 'units'),
            // Whole dollars and yen, by date, in a currency that is a setting.
            Metric::money('billed', 'Billed', 'Bills by date.', fn () => DB::table('example_people')->value('plan') ?? 'CAD', fn (string $currency) => $currency === 'JPY' ? 1 : 0.01)
                ->sum(fn () => DB::table('example_bills'), 'billed_on', 'total', 'currency', onDate: true),
            Metric::count('paying_now', 'Paying now', 'People on the paid plan.')
                // An extra column with a binding, as withCount() adds, must not get in the way.
                ->currentSnapshot(fn () => DB::table('example_people')->selectRaw('id, ? as label', ['x'])->where('plan', 'paid')),
            Metric::money('given', 'Given', 'Payments, once there are three.', 'USD')
                ->currentSnapshot(fn () => DB::table('example_payments'), 'amount', 'currency')
                ->withheldUnless(fn () => DB::table('example_payments')->count() >= 3, 'Shown from three payments on.'),
            Metric::count('downloads', 'Downloads', 'Not kept.')->unavailable('not_tracked', 'Downloads are not recorded.', 'sum'),
            Metric::count('broken', 'Broken', 'Reads a table that is not there.')->sum(fn () => DB::table('example_missing'), 'created_at'),
        ];
    }

    public function recordTypes(): array
    {
        return [
            new RecordType(
                key: 'person', name: 'People', description: 'People with an account.', personal: true, defaultSort: '-created_at',
                // Every column on purpose: what isn't declared below must stay hidden all the same.
                query: fn () => DB::table('example_people'),
                fields: [
                    Field::string('name', 'Masked name.')->masked('name'),
                    Field::string('email', 'Masked email.')->masked('email'),
                    Field::string('phone', 'Masked phone.')->masked('phone'),
                    Field::string('plan', 'Plan.')->values(['free', 'paid'])->filterable(),
                    Field::datetime('created_at', 'When they signed up.')->filterable()->sortable(),
                    Field::text('bio', 'What they wrote.')->masked('text')->detailOnly(),
                ],
            ),
            new RecordType(
                key: 'article', name: 'Articles', description: 'Published articles.', personal: false, defaultSort: 'title',
                query: fn () => DB::table('example_articles')->where('is_live', true),
                fields: [
                    Field::string('title', 'Title.')->searchable()->filterable()->sortable(),
                    Field::list('tags', 'Tags.')
                        ->value(fn ($row) => json_decode($row->tags ?? '[]'))
                        ->filterable()
                        ->filterUsing(fn ($query, string $tag) => $query->where('tags', 'like', '%"'.$tag.'"%')),
                    Field::url('url', 'Link.'),
                    Field::integer('views', 'Views.')->filterable()->sortable(),
                    Field::number('score', 'Score.')->filterable(),
                    Field::boolean('is_live', 'Whether it is live.')->filterable(),
                    Field::money('price', 'Price.')->value(fn ($row) => ['currency' => 'usd', 'amount_minor' => $row->views]),
                    Field::date('published_on', 'Publication date.')->filterable(),
                    Field::text('body', 'The article.')->detailOnly(),
                ],
                idType: 'uuid',
            ),
        ];
    }
}
