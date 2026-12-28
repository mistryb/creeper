<?php

namespace Tests\Feature\Portfolio;

use App\Mcp\Portfolio\Contract;
use App\Mcp\Portfolio\Records\Field;
use App\Mcp\Portfolio\Records\Masker;
use App\Mcp\Portfolio\Records\RecordType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Portfolio\CallsPortfolio;
use Tests\Support\Portfolio\ExamplePortfolio;
use Tests\TestCase;

/**
 * The shared part of the portfolio MCP server: what records show, what they
 * hide, and how they are searched and paged. The same in every app.
 */
class PortfolioRecordsTest extends TestCase
{
    use CallsPortfolio;

    protected function setUp(): void
    {
        parent::setUp();

        config(['portfolio.definition' => ExamplePortfolio::class]);
        $this->usePortfolioToken();
        ExamplePortfolio::createTables();
    }

    protected function tearDown(): void
    {
        ExamplePortfolio::dropTables();

        parent::tearDown();
    }

    /**
     * @return list<array{'name'|'email'|'phone'|'text', string, ?string}>
     */
    public static function masks(): array
    {
        return [
            ['name', 'Jane van Doe', 'J*** D***'],
            ['name', 'Pelé', 'P***'],
            ['name', "  Émile \u{00A0} Zola ", 'É*** Z***'],
            ['name', "\u{FEFF}王 小明", '王*** 小***'],
            ['name', 'jane@example.com', 'j***'],
            ['name', '   ', null],
            ['email', 'jane@bbc.co.uk', 'j***@b***.uk'],
            ['email', 'j@x.io', 'j***@x***.io'],
            ['email', 'jane@localhost', 'j***@l***'],
            ['email', 'not an email', '***'],
            ['email', 'a@b@c.com', '***'],
            ['email', '', null],
            ['phone', '+1 416 555 0134', '***34'],
            ['phone', '123456', '***'],
            ['phone', '', null],
            ['text', 'Call +1 (416) 555-0134 or mail jane.doe+x@example.co.uk.', 'Call [phone] or mail [email].'],
            ['text', '416.555.0134, 416 555 0135', '[phone], [phone]'],
            ['text', 'Card 4242 4242 4242 4242 here', 'Card [phone] here'],
            ['text', 'It has 1,200 stars and 45 forks @github', 'It has 1,200 stars and 45 forks @github'],
        ];
    }

    #[DataProvider('masks')]
    public function test_masking(string $how, string $value, ?string $expected): void
    {
        $this->assertSame($expected, Masker::mask($how, $value));
        $pattern = json_decode(file_get_contents(Contract::path()))->masked_value_patterns->{$how} ?? null;

        if ($pattern !== null && $expected !== null) {
            $this->assertMatchesRegularExpression('~'.$pattern.'~Du', $expected);
        }
    }

    public function test_people_are_masked_and_hidden_columns_never_leave(): void
    {
        $id = $this->person(['name' => 'Jane van Doe', 'email' => 'jane@bbc.co.uk', 'phone' => '+1 416 555 0134', 'bio' => 'Mail jane@bbc.co.uk', 'secret' => 'PLANTED-SECRET', 'created_at' => '2026-01-02 03:04:05']);

        $found = $this->tool('search_records', ['type' => 'person']);
        $this->assertSame([[
            'id' => $id,
            'fields' => ['name' => 'J*** D***', 'email' => 'j***@b***.uk', 'phone' => '***34', 'plan' => 'free', 'created_at' => '2026-01-02T03:04:05Z'],
            'truncated' => [],
        ]], $found['records']);

        $record = $this->tool('get_record', ['type' => 'person', 'id' => $id]);
        $this->assertSame('Mail [email]', $record['record']['fields']['bio']);

        foreach ([$found, $record, $this->tool('app_info')] as $answer) {
            $this->assertStringNotContainsString('PLANTED', json_encode($answer));
            $this->assertStringNotContainsString('secret', json_encode($answer));
        }
    }

    public function test_a_masked_field_cannot_confirm_its_value(): void
    {
        $this->person(['name' => 'Jane Doe', 'email' => 'jane@example.com']);

        $this->toolError('search_records', ['type' => 'person', 'query' => 'jane@example.com'], 'invalid_input', 'query');

        foreach (['name', 'email', 'phone'] as $field) {
            $this->toolError('search_records', ['type' => 'person', 'filters' => [$field => 'jane@example.com']], 'invalid_input', "filters.{$field}");
            $this->toolError('search_records', ['type' => 'person', 'sort' => $field], 'invalid_input', 'sort');
        }
    }

    public function test_a_hidden_column_is_answered_like_one_that_does_not_exist(): void
    {
        foreach (['filters', 'sort'] as $input) {
            $messages = [];

            foreach (['secret', 'nothing'] as $column) {
                $error = $this->toolError('search_records', ['type' => 'person', $input => $input === 'sort' ? $column : [$column => 'x']], 'unknown_field');
                $messages[] = str_replace($column, '?', json_encode($error));
            }

            $this->assertSame($messages[0], $messages[1]);
        }
    }

    public function test_definitions_that_would_leak_are_refused(): void
    {
        $definitions = [
            fn () => Field::string('email', 'x')->masked('email')->searchable(),
            fn () => Field::string('email', 'x')->filterable()->masked('email'),
            fn () => Field::string('email', 'x')->masked('email')->sortable(),
            fn () => Field::string('email', 'x')->values(['a@b.c'])->masked('email'),
            fn () => Field::integer('phone', 'x')->masked('phone'),
            fn () => new RecordType('person', 'x', 'x', false, 'id', fn () => null, [
                Field::integer('id', 'x')->sortable(), Field::string('name', 'x')->masked('name'),
            ]),
        ];

        foreach ($definitions as $index => $define) {
            try {
                $define();
                $this->fail("Definition {$index} should be refused.");
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_pages_do_not_overlap_when_the_sort_ties(): void
    {
        $ids = [];

        foreach (range(1, 7) as $i) {
            $ids[] = $this->person(['created_at' => '2026-01-01 00:00:00']);
        }

        $seen = [];
        $cursor = null;
        $pages = 0;

        do {
            $page = $this->tool('search_records', ['type' => 'person', 'limit' => 3, ...$cursor === null ? [] : ['cursor' => $cursor]]);
            $this->assertSame(7, $page['total']);
            $seen = [...$seen, ...array_column($page['records'], 'id')];
            $cursor = $page['next_cursor'];
            $pages++;
        } while ($cursor !== null);

        $this->assertSame(3, $pages);
        $this->assertSame(array_reverse($ids), $seen);
    }

    public function test_page_limits(): void
    {
        foreach (range(1, 60) as $i) {
            $this->person([]);
        }

        $this->assertCount(20, $this->tool('search_records', ['type' => 'person'])['records']);
        $this->assertCount(50, $this->tool('search_records', ['type' => 'person', 'limit' => 50])['records']);
        $this->toolError('search_records', ['type' => 'person', 'limit' => 51], 'invalid_input', 'limit');
        $this->assertCount(10, $this->tool('search_records', ['type' => 'person', 'limit' => 50, 'cursor' => $this->tool('search_records', ['type' => 'person', 'limit' => 50])['next_cursor']])['records']);
    }

    public function test_a_cursor_only_works_with_the_same_search(): void
    {
        foreach (range(1, 5) as $i) {
            $this->person([]);
        }

        $search = ['type' => 'person', 'limit' => 2, 'filters' => ['plan' => 'free']];
        $cursor = $this->tool('search_records', $search)['next_cursor'];
        $this->tool('search_records', [...$search, 'cursor' => $cursor]);
        // Spelling out a default is the same search.
        $this->tool('search_records', [...$search, 'sort' => '-created_at', 'cursor' => $cursor]);

        foreach ([['limit' => 3], ['filters' => ['plan' => 'paid']], ['sort' => 'created_at'], ['cursor' => 'eyJvZmZzZXQiOjJ9'], ['cursor' => $cursor.'x'], ['cursor' => '!!!']] as $change) {
            $this->toolError('search_records', [...$search, 'cursor' => $cursor, ...$change], 'invalid_input', 'cursor');
        }

        $this->assertStringNotContainsString('free', base64_decode($cursor));
    }

    public function test_searching_text(): void
    {
        $this->article(['title' => '100% Open_Source!']);
        $this->article(['title' => '1000 opensource tools', 'internal_note' => 'findme', 'body' => 'findme']);

        $this->assertSame(1, $this->tool('search_records', ['type' => 'article', 'query' => '100%'])['total']);
        $this->assertSame(1, $this->tool('search_records', ['type' => 'article', 'query' => 'N_S'])['total']);
        $this->assertSame(1, $this->tool('search_records', ['type' => 'article', 'query' => 'source!'])['total']);
        $this->assertSame(2, $this->tool('search_records', ['type' => 'article', 'query' => 'OPEN'])['total']);
        $this->assertSame(0, $this->tool('search_records', ['type' => 'article', 'query' => "' or 1=1 --"])['total']);
        // A match in a field that isn't searchable, or isn't declared, is no match.
        $this->assertSame(0, $this->tool('search_records', ['type' => 'article', 'query' => 'findme'])['total']);
    }

    public function test_filters(): void
    {
        $this->article(['title' => 'One', 'tags' => '["a","b"]', 'views' => 5, 'score' => 1.5, 'published_on' => '2026-01-01']);
        $this->article(['title' => 'Two', 'tags' => '["b"]', 'views' => 7, 'score' => 2, 'published_on' => '2026-01-02']);
        $titles = fn (array $filters) => array_map(fn ($record) => $record['fields']['title'], $this->tool('search_records', ['type' => 'article', 'filters' => (object) $filters])['records']);

        $this->assertSame(['One', 'Two'], $titles([]));
        $this->assertSame(['One'], $titles(['title' => 'One']));
        $this->assertSame(['One', 'Two'], $titles(['tags' => 'b']));
        $this->assertSame(['One'], $titles(['tags' => 'a', 'views' => 5]));
        $this->assertSame([], $titles(['tags' => 'a', 'views' => 7]));
        $this->assertSame(['Two'], $titles(['score' => 2]));
        $this->assertSame(['One', 'Two'], $titles(['is_live' => true]));
        $this->assertSame([], $titles(['views' => 9_000_000_000_000]));

        // Start inclusive, end exclusive. A date counts as its midnight.
        $this->assertSame(['One'], $titles(['published_on' => ['start' => '2026-01-01', 'end' => '2026-01-02']]));
        $this->assertSame(['Two'], $titles(['published_on' => ['start' => '2026-01-01T00:00:01Z']]));
        $this->assertSame(['One', 'Two'], $titles(['published_on' => ['end' => '2026-01-02T00:00:01Z']]));

        foreach ([
            ['views' => '5'], ['views' => 5.5], ['is_live' => 1], ['title' => 5], ['score' => '2'], ['tags' => ['a' => 'b']],
            ['published_on' => '2026-01-01'], ['published_on' => ['from' => '2026-01-01']], ['title' => ['start' => 'a']],
        ] as $filters) {
            $this->toolError('search_records', ['type' => 'article', 'filters' => $filters], 'invalid_input', 'filters.'.array_key_first($filters));
        }

        $this->toolError('search_records', ['type' => 'article', 'filters' => ['published_on' => ['start' => '2026-02-31']]], 'invalid_input', 'filters.published_on.start');
        $this->assertSame(['free', 'paid'], $this->toolError('search_records', ['type' => 'person', 'filters' => ['plan' => 'gold']], 'invalid_input', 'filters.plan')['allowed']);
        $this->toolError('search_records', ['type' => 'article', 'filters' => array_fill_keys(array_map(fn ($i) => "field_{$i}", range(1, 11)), 'x')], 'invalid_input', 'filters');
    }

    public function test_ids_match_whole_or_not_at_all(): void
    {
        $id = $this->person([]);
        $uuid = $this->article(['title' => 'One']);
        $hidden = $this->article(['title' => 'Draft', 'is_live' => false]);

        $this->assertSame($id, $this->tool('get_record', ['type' => 'person', 'id' => $id])['record']['id']);
        $this->assertSame($uuid, $this->tool('get_record', ['type' => 'article', 'id' => $uuid])['record']['id']);

        $answers = [];

        foreach (["{$id}abc", "0{$id}", '999999', '99999999999', '99999999999999999999999999', "-{$id}"] as $wrong) {
            $answers[] = $this->toolError('get_record', ['type' => 'person', 'id' => $wrong], 'not_found', 'id');
        }

        foreach ([strtoupper($uuid), (string) Str::uuid(), '12', $hidden] as $wrong) {
            $answers[] = $this->toolError('get_record', ['type' => 'article', 'id' => $wrong], 'not_found', 'id');
        }

        $this->assertCount(1, array_unique(array_map('json_encode', $answers)));
    }

    public function test_values_are_typed_and_cleaned(): void
    {
        $id = $this->article([
            'title' => "Bell\x07 and\ttab\nline\r\u{0085}", 'views' => 1299, 'score' => 2.5, 'published_on' => '2026-01-02',
            'tags' => '["a"]', 'url' => 'https://example.com/a?page=2',
        ]);

        $this->assertSame([
            'title' => "Bell and\ttab\nline", 'tags' => ['a'], 'url' => 'https://example.com/a?page=2', 'views' => 1299, 'score' => 2.5, 'is_live' => true,
            'price' => ['currency' => 'USD', 'amount_minor' => 1299], 'published_on' => '2026-01-02', 'body' => null,
        ], $this->tool('get_record', ['type' => 'article', 'id' => $id])['record']['fields']);

        foreach (['ftp://example.com', 'javascript:alert(1)', 'mailto:jane@example.com', 'https://jane:pw@example.com', 'https://example.com/f?X-Amz-Signature=abc', 'https://example.com/f?a=1&access_token=abc', 'https://example.com/f?%73ig=abc'] as $url) {
            $id = $this->article(['title' => 'x', 'url' => $url]);
            $this->assertNull($this->tool('get_record', ['type' => 'article', 'id' => $id])['record']['fields']['url'], $url);
        }
    }

    public function test_long_values_are_cut_and_named(): void
    {
        $id = $this->article(['title' => str_repeat('é', 250), 'body' => str_repeat('é', 4001), 'tags' => json_encode(range(100, 160)), 'url' => 'https://example.com/'.str_repeat('a', 600)]);
        $record = $this->tool('get_record', ['type' => 'article', 'id' => $id])['record'];

        $this->assertSame(['tags', 'url', 'body'], $record['truncated']);
        $this->assertSame(250, mb_strlen($record['fields']['title']));
        $this->assertCount(50, $record['fields']['tags']);
        $this->assertSame(500, mb_strlen($record['fields']['url']));
        $this->assertSame(4000, mb_strlen($record['fields']['body']));
        $this->assertStringEndsWith('é…', $record['fields']['body']);
    }

    public function test_a_page_stays_under_the_size_cap_by_returning_fewer_records(): void
    {
        // About 150 KB each once cut: 50 tags of 500 characters that take 6 bytes each in JSON.
        foreach (range(1, 4) as $i) {
            $this->article(['title' => "Big {$i}", 'tags' => json_encode(array_fill(0, 50, str_repeat('é', 500)))]);
        }

        $seen = [];
        $cursor = null;

        do {
            $page = $this->tool('search_records', ['type' => 'article', 'limit' => 50, ...$cursor === null ? [] : ['cursor' => $cursor]]);
            $this->assertCount(1, $page['records']);
            $this->assertSame(4, $page['total']);
            $seen[] = $page['records'][0]['fields']['title'];
            $cursor = $page['next_cursor'];
        } while ($cursor !== null);

        $this->assertSame(['Big 1', 'Big 2', 'Big 3', 'Big 4'], $seen);
    }

    public function test_a_record_that_is_too_big_alone_is_cut_shorter(): void
    {
        $definition = new class extends ExamplePortfolio
        {
            public function recordTypes(): array
            {
                return [new RecordType(
                    key: 'article', name: 'Articles', description: 'Huge.', personal: false, defaultSort: 'title', idType: 'uuid',
                    query: fn () => DB::table('example_articles'),
                    fields: [
                        Field::string('title', 'Title.')->sortable(),
                        ...array_map(fn (int $i) => Field::list("list_{$i}", 'A list.')->value(fn () => array_fill(0, 50, str_repeat('é', 500))), range(1, 4)),
                    ],
                )];
            }
        };
        $this->app->bind(ExamplePortfolio::class, fn () => $definition);
        $id = $this->article(['title' => 'Huge']);

        // The helper checks the size of both.
        $record = $this->tool('get_record', ['type' => 'article', 'id' => $id])['record'];
        $this->assertSame(['list_1', 'list_2', 'list_3', 'list_4'], $record['truncated']);
        $this->assertSame('Huge', $record['fields']['title']);
        $this->assertCount(1, $this->tool('search_records', ['type' => 'article'])['records']);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function person(array $values): string
    {
        return (string) DB::table('example_people')->insertGetId([...['name' => 'Ann Lee', 'created_at' => '2026-01-01 00:00:00'], ...$values]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function article(array $values): string
    {
        $id = (string) Str::uuid();
        DB::table('example_articles')->insert(['id' => $id, ...$values]);

        return $id;
    }
}
