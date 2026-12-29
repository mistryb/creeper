<?php

namespace App\Mcp\Portfolio;

use App\Mcp\Portfolio\Metrics\Metric;
use App\Mcp\Portfolio\Records\RecordType;
use LogicException;

/**
 * The app's definition, checked against the contract and ready to look up.
 */
final class Portfolio
{
    /** @var array<string, Metric> */
    private array $metrics = [];

    /** @var array<string, RecordType> */
    private array $recordTypes = [];

    public readonly string $timezone;

    public function __construct(private readonly PortfolioDefinition $definition)
    {
        $this->timezone = $definition->timezone();

        foreach ($definition->metrics() as $metric) {
            $this->metrics[$metric->key] = isset($this->metrics[$metric->key])
                ? throw new LogicException("The metric {$metric->key} is declared twice.")
                : $metric;
        }

        foreach ($definition->recordTypes() as $type) {
            $this->recordTypes[$type->key] = isset($this->recordTypes[$type->key])
                ? throw new LogicException("The record type {$type->key} is declared twice.")
                : $type;
        }

        foreach (Contract::standardMetrics() as $standard) {
            $metric = $this->metrics[$standard->key] ?? throw new LogicException("The shared metric {$standard->key} is missing. Declare it as unavailable if the app has no such thing.");

            if ($metric->unit !== $standard->unit || $metric->aggregation() !== $standard->aggregation) {
                throw new LogicException("The shared metric {$standard->key} must be a {$standard->unit} with aggregation {$standard->aggregation}.");
            }
        }

        if (! isset($this->metrics[$definition->keyMetric()])) {
            throw new LogicException('The key metric is not one of the declared metrics.');
        }
    }

    public static function current(): self
    {
        return new self(app(config('portfolio.definition')));
    }

    public function metric(string $key): Metric
    {
        return $this->metrics[$key] ?? throw PortfolioException::unknownMetric($key, array_keys($this->metrics));
    }

    public function keyMetric(): Metric
    {
        return $this->metrics[$this->definition->keyMetric()];
    }

    public function recordType(string $key): RecordType
    {
        return $this->recordTypes[$key] ?? throw PortfolioException::unknownType($key, array_keys($this->recordTypes));
    }

    /**
     * @return array<string, mixed>
     */
    public function info(): array
    {
        return [
            'contract_version' => Contract::version(),
            'app' => $this->definition->app(),
            'key_metric' => $this->definition->keyMetric(),
            'metrics' => array_map(fn (Metric $metric) => $metric->toArray(), array_values($this->metrics)),
            'record_types' => array_map(fn (RecordType $type) => $type->toArray(), array_values($this->recordTypes)),
        ];
    }
}
