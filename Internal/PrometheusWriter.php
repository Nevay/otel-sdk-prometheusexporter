<?php declare(strict_types=1);
namespace Nevay\OTelSDK\Prometheus\Internal;

use Amp\ByteStream\WritableStream;
use Closure;
use Nevay\OTelSDK\Common\InstrumentationScope;
use Nevay\OTelSDK\Common\Resource;
use Nevay\OTelSDK\Metrics\Data\Data;
use Nevay\OTelSDK\Metrics\Data\DataPoint;
use Nevay\OTelSDK\Metrics\Data\Exemplar;
use Nevay\OTelSDK\Metrics\Data\ExponentialHistogram;
use Nevay\OTelSDK\Metrics\Data\Gauge;
use Nevay\OTelSDK\Metrics\Data\Histogram;
use Nevay\OTelSDK\Metrics\Data\Metric;
use Nevay\OTelSDK\Metrics\Data\Sum;
use Nevay\OTelSDK\Metrics\Data\Temporality;
use Nevay\OTelSDK\Prometheus\Internal\ByteStream\LengthStream;
use Nevay\OTelSDK\Prometheus\Internal\EscapingScheme\UnderscoresEscaping;
use Nevay\OTelSDK\Prometheus\Internal\ExpositionFormat\PrometheusFormat;
use Nevay\OTelSDK\Prometheus\Internal\Struct\MetricFamily;
use Nevay\OTelSDK\Prometheus\Internal\Struct\MetricLabels;
use Nevay\OTelSDK\Prometheus\Internal\UnitResolver\CachedUnitResolver;
use Nevay\OTelSDK\Prometheus\Internal\UnitResolver\UcumUnitResolver;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Traversable;
use function array_is_list;
use function array_multisort;
use function assert;
use function base64_encode;
use function count;
use function explode;
use function gettype;
use function is_finite;
use function is_string;
use function ksort;
use function mb_check_encoding;
use function preg_match;
use function spl_object_id;
use function sprintf;
use function str_ends_with;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strcmp;
use function strlen;
use function strtr;
use function substr;
use const INF;

/**
 * @internal
 */
final class PrometheusWriter {

    public function __construct(
        private readonly bool $suffixesEnabled = true,
        private readonly bool $scopeInfoEnabled = true,
        private readonly bool $targetInfoEnabled = true,
        private readonly bool $jobInfoEnabled = true,
        private readonly bool $timestampsEnabled = true,
        private readonly ?Closure $resourceConstantLabels = null,
        private readonly EscapingScheme $escapingScheme = new UnderscoresEscaping(),
        private readonly ExpositionFormat $format = new PrometheusFormat(),
        private readonly UnitResolver $unitResolver = new UcumUnitResolver(),
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * @param iterable<Metric> $batch
     */
    public function write(WritableStream $stream, iterable $batch): void {
        /** @var array<int, array<int, MetricLabels>> $resourceLabels */
        /** @var array<int, array<int, MetricLabels>> $constantLabels */
        /** @var array<string, MetricFamily> $metricFamilies */
        $resourceLabels = [];
        $constantLabels = [];
        $metricFamilies = [];
        $targetInfoWritten = false;
        $unitResolver = new CachedUnitResolver($this->unitResolver);
        foreach ($batch as $metric) {
            if ($metric->data->dataPoints === []) {
                continue;
            }

            $type = match (true) {
                default => null,
                $metric->data instanceof Gauge,
                $metric->data instanceof Sum && $metric->data->temporality === Temporality::Cumulative && !$metric->data->monotonic,
                    => PrometheusType::Gauge,
                $metric->data instanceof Sum && $metric->data->temporality === Temporality::Cumulative && $metric->data->monotonic,
                    => PrometheusType::Counter,
                $metric->data instanceof Histogram && $metric->data->temporality === Temporality::Cumulative,
                    => PrometheusType::Histogram,
            };

            if ($type === null) {
                $this->logger->warning('Dropping prometheus metric {name} from scope {scope} with unsupported aggregation {aggregation}', ['name' => $metric->descriptor->name, 'scope' => $metric->descriptor->instrumentationScope->name, 'aggregation' => self::aggregationName($metric->data)]);
                continue;
            }

            if ($this->targetInfoEnabled && !$targetInfoWritten) {
                $targetInfoWritten = $this->writeTargetInfo($stream, $metric->resource);
            }

            $typeSuffix = $this->format->typeSuffix($type);

            $name = $this->escapingScheme->escapeName($metric->descriptor->name);
            if ($this->suffixesEnabled && $typeSuffix !== null && str_ends_with($name, $typeSuffix)) {
                $name = substr($name, 0, -strlen($typeSuffix));
            }

            $unit = $metric->descriptor->unit !== null
                ? $unitResolver->resolve($metric->descriptor->unit)
                : null;
            if ($this->suffixesEnabled && $unit !== null && !self::hasUnitSuffix($name, null, $unit)) {
                $name .= '_';
                $name .= $unit;
            }
            if ($this->suffixesEnabled && $typeSuffix !== null) {
                $name .= $typeSuffix;
            }

            $metricFamily = $metricFamilies[$name] ??= new MetricFamily($name, $unit, $metric->descriptor->description, $type, $typeSuffix);

            if ($metricFamily->type !== $type) {
                $this->logger->error('Dropping conflicting prometheus metric {name}', ['name' => $name, 'type' => $metricFamily->type, 'conflicting_type' => $type]);
                continue;
            }
            if ($metricFamily->unit !== $unit) {
                $this->logger->error('Ignoring conflicting unit of prometheus metric {name}', ['name' => $name, 'unit' => $metricFamily->unit, 'conflicting_unit' => $unit]);
            }
            if ($metricFamily->description !== $metric->descriptor->description) {
                $this->logger->warning('Ignoring conflicting description of prometheus metric {name}', ['name' => $name, 'description' => $metricFamily->description, 'conflicting_description' => $metric->descriptor->description]);
            }

            $metricFamily->metrics[] = $metric;

            $resourceId = spl_object_id($metric->resource);
            $scopeId = spl_object_id($metric->descriptor->instrumentationScope);

            $resourceLabels[$resourceId] ??= $this->computeConstantLabels($this->constantResourceLabels($metric->resource));
            $constantLabels[$resourceId][$scopeId] ??= $this->computeConstantLabels($this->constantScopeLabel($metric->descriptor->instrumentationScope), $resourceLabels[$resourceId]);
        }
        unset($batch, $resourceLabels, $unitResolver);
        ksort($metricFamilies);

        foreach ($metricFamilies as $metricFamily) {
            $this->writeHeader($stream, $metricFamily->name, $metricFamily->unit, $metricFamily->description, $metricFamily->type, $metricFamily->typeSuffix);

            foreach ($metricFamily->metrics as $metric) {
                $resourceId = spl_object_id($metric->resource);
                $scopeId = spl_object_id($metric->descriptor->instrumentationScope);
                $labels = $constantLabels[$resourceId][$scopeId];

                match ($metricFamily->type) {
                    PrometheusType::Gauge => $this->writePrometheusGauge($stream, $metricFamily->name, $metricFamily->typeSuffix, $metric, $labels),
                    PrometheusType::Counter => $this->writePrometheusCounter($stream, $metricFamily->name, $metricFamily->typeSuffix, $metric, $labels),
                    PrometheusType::Histogram => $this->writePrometheusHistogram($stream, $metricFamily->name, $metricFamily->typeSuffix, $metric, $labels),
                };
            }
        }

        $stream->write("# EOF\n");
    }

    /**
     * @return bool whether the target info family was written
     */
    private function writeTargetInfo(WritableStream $stream, Resource $resource): bool {
        if (!$resource->attributes->count()) {
            return false;
        }

        if ($this->format->supportsTargetInfo()) {
            $stream->write("# TYPE target info\n# HELP target Target metadata\ntarget_info{");
        } else {
            $stream->write("# TYPE target_info gauge\n# HELP target_info Target metadata\ntarget_info{");
        }
        $this->writeLabels($stream, $resource->attributes, $this->jobAttributes($resource));
        $stream->write("} 1\n");

        return true;
    }

    /**
     * @param Metric<Gauge|Sum> $metric
     */
    private function writePrometheusGauge(WritableStream $stream, string $name, ?string $typeSuffix, Metric $metric, MetricLabels $constantLabels): void {
        foreach ($metric->data->dataPoints as $dataPoint) {
            $this->writeValue($stream, $name, '', $typeSuffix, $dataPoint->value, $dataPoint->timestamp, $dataPoint, [], $constantLabels);
        }
    }

    /**
     * @param Metric<Sum> $metric
     */
    private function writePrometheusCounter(WritableStream $stream, string $name, ?string $typeSuffix, Metric $metric, MetricLabels $constantLabels): void {
        foreach ($metric->data->dataPoints as $dataPoint) {
            $this->writeValue($stream, $name, '_total', $typeSuffix, $dataPoint->value, $dataPoint->timestamp, $dataPoint, [], $constantLabels, $this->format->selectExemplar($dataPoint->exemplars));
            if ($this->format->supportsCreated()) {
                $this->writeValue($stream, $name, '_created', $typeSuffix, $this->format->formatTimestamp($dataPoint->startTimestamp), $dataPoint->timestamp, $dataPoint, [], $constantLabels);
            }
        }
    }

    /**
     * @param Metric<Histogram> $metric
     */
    private function writePrometheusHistogram(WritableStream $stream, string $name, ?string $typeSuffix, Metric $metric, MetricLabels $constantLabels): void {
        foreach ($metric->data->dataPoints as $dataPoint) {
            $runningCount = 0;
            $lowerBound = null;
            for ($i = 0; $i < count($dataPoint->bucketCounts); $i++) {
                $runningCount += $dataPoint->bucketCounts[$i];
                $upperBound = $dataPoint->explicitBounds[$i] ?? +INF;

                // A bucket only carries an exemplar that fell into that very bucket, and at most one.
                $exemplar = $this->format->selectExemplar($dataPoint->exemplars, $lowerBound, (float) $upperBound);
                $this->writeValue($stream, $name, '_bucket', $typeSuffix, $runningCount, $dataPoint->timestamp, $dataPoint, ['le' => $upperBound], $constantLabels, $exemplar);
                $lowerBound = (float) $upperBound;
            }
            if ($dataPoint->sum !== null) {
                $this->writeValue($stream, $name, '_sum', $typeSuffix, $dataPoint->sum, $dataPoint->timestamp, $dataPoint, [], $constantLabels);
            }
            assert($runningCount === $dataPoint->count);
            $this->writeValue($stream, $name, '_count', $typeSuffix, $dataPoint->count, $dataPoint->timestamp, $dataPoint, [], $constantLabels);
            if ($this->format->supportsCreated()) {
                $this->writeValue($stream, $name, '_created', $typeSuffix, $this->format->formatTimestamp($dataPoint->startTimestamp), $dataPoint->timestamp, $dataPoint, [], $constantLabels);
            }
        }
    }

    private function writeHeader(WritableStream $stream, string $name, ?string $unit, ?string $description, PrometheusType $type, ?string $typeSuffix): void {
        // OpenMetrics 1.0.0, "Text format -> MetricFamily -> MetricFamily metadata": "If a unit is
        // specified it MUST be provided in a UNIT metadata line. In addition, an underscore and the
        // unit MUST be the suffix of the MetricFamily name", and `# TYPE foo counter` plus
        // `# UNIT foo seconds` is the spec's example of an invalid family.
        $unitSuffix = $unit !== null && self::hasUnitSuffix($name, $typeSuffix, $unit);

        if (self::isLegacyMetricName($name)) {
            $stream->write('# TYPE ');
            $this->writeString($stream, $name);
            $stream->write(' ');
            $this->writeString($stream, $type->value);
            $stream->write("\n");
            if ($unitSuffix) {
                $stream->write('# UNIT ');
                $this->writeString($stream, $name);
                $stream->write(' ');
                $this->writeString($stream, $unit);
                $stream->write("\n");
            }
            if ($description !== null) {
                $stream->write('# HELP ');
                $this->writeString($stream, $name);
                $stream->write(' ');
                $this->writeQuoted($stream, $description);
                $stream->write("\n");
            }
        } else {
            $stream->write('# TYPE "');
            $this->writeQuoted($stream, $name);
            $stream->write('" ');
            $this->writeString($stream, $type->value);
            $stream->write("\n");
            if ($unitSuffix) {
                $stream->write('# UNIT "');
                $this->writeQuoted($stream, $name);
                $stream->write('" ');
                $this->writeString($stream, $unit);
                $stream->write("\n");
            }
            if ($description !== null) {
                $stream->write('# HELP "');
                $this->writeQuoted($stream, $name);
                $stream->write('" ');
                $this->writeQuoted($stream, $description);
                $stream->write("\n");
            }
        }
    }

    /**
     * Whether the unit is written to the family name as `_` + unit, which is the condition both the
     * name builder above and a `# UNIT` metadata line depend on. The type suffix is appended after the
     * unit, so it is not part of that suffix; OpenMetrics itself notes that a unit "might make it an
     * infix in the text format".
     */
    private static function hasUnitSuffix(string $name, ?string $typeSuffix, string $unit): bool {
        if ($typeSuffix !== null && str_ends_with($name, $typeSuffix)) {
            $name = substr($name, 0, -strlen($typeSuffix));
        }

        return str_ends_with($name, $unit) && ($name[~strlen($unit)] ?? '') === '_';
    }

    private static function aggregationName(Data $data): string {
        $name = match (true) {
            $data instanceof ExponentialHistogram => 'ExponentialHistogram',
            $data instanceof Histogram => 'Histogram',
            $data instanceof Sum => 'Sum',
            $data instanceof Gauge => 'LastValue',
        };

        if (($data instanceof Sum || $data instanceof Histogram || $data instanceof ExponentialHistogram)
            && $data->temporality === Temporality::Delta) {
            $name .= ' (delta)';
        }

        return $name;
    }

    /**
     * @param float|int|string $value sample value, or a number already rendered by the exposition
     *        format, which is how a `_created` sample keeps its exact per-format scale
     */
    private function writeValue(WritableStream $stream, string $name, string $suffix, ?string $typeSuffix, float|int|string $value, int $timestamp, DataPoint $dataPoint, array $additionalAttributes, MetricLabels $constantLabels, ?Exemplar $exemplar = null): void {
        if (self::isLegacyMetricName($name)) {
            $this->writeString($stream, $name);
            if ($suffix !== $typeSuffix) {
                $this->writeString($stream, $suffix);
            }
            if ($dataPoint->attributes->count() || $additionalAttributes || $constantLabels->values) {
                $stream->write('{');
                $this->writeLabels($stream, $dataPoint->attributes, $additionalAttributes, $constantLabels);
                $stream->write('}');
            }
        } else {
            $stream->write('{"');
            $this->writeQuoted($stream, $name);
            if ($suffix !== $typeSuffix) {
                $this->writeQuoted($stream, $suffix);
            }
            $stream->write('"');
            if ($dataPoint->attributes->count() || $additionalAttributes || $constantLabels->values) {
                $stream->write(',');
                $this->writeLabels($stream, $dataPoint->attributes, $additionalAttributes, $constantLabels);
            }
            $stream->write('}');
        }
        $stream->write(' ');
        is_string($value)
            ? $this->writeString($stream, $value)
            : $this->writeNumber($stream, $value);
        if ($this->timestampsEnabled) {
            $stream->write(' ');
            $this->writeString($stream, $this->format->formatTimestamp($timestamp));
        }
        if ($exemplar) {
            $labels = [];
            if ($exemplar->spanContext) {
                $labels['trace_id'] = $exemplar->spanContext->getTraceId();
                $labels['span_id'] = $exemplar->spanContext->getSpanId();
            }
            $attributes = $exemplar->attributes->toArray();
            if ($exemplar->spanContext !== null) {
                $filtered = [];
                foreach ($attributes as $key => $value) {
                    if (!in_array($this->escapingScheme->escapeName($key), ['trace_id', 'span_id'], true)) {
                        $filtered[$key] = $value;
                    }
                }

                $attributes = $filtered;
            }

            $buffer = new LengthStream();
            $this->writeLabels($buffer, $labels, $attributes);
            $buffer->end();

            $stream->write(' # {');
            $buffer->length() <= 128
                ? $this->writeLabels($stream, $labels, $attributes)
                : $this->writeLabels($stream, $labels);
            $stream->write('} ');
            $this->writeNumber($stream, $exemplar->value);
            $stream->write(' ');
            $this->writeString($stream, $this->format->formatTimestamp($exemplar->timestamp));
        }
        $stream->write("\n");
    }

    private function computeConstantLabels(iterable $attributes, MetricLabels $metricLabels = new MetricLabels([], [], [])): MetricLabels {
        $sanitizedLabels = $metricLabels->sanitizedLabels;
        $labels = $metricLabels->labels;
        $values = $metricLabels->values;
        foreach ($attributes as $label => $value) {
            $sanitizedLabels[] = $this->escapingScheme->escapeName($label);
            $labels[] = $label;
            $values[] = $value;
        }
        array_multisort($sanitizedLabels, $labels, $values);

        return new MetricLabels($sanitizedLabels, $labels, $values);
    }

    private function writeLabels(WritableStream $stream, iterable $attributes, iterable $additionalAttributes = [], MetricLabels $constantLabels = new MetricLabels([], [], [])): void {
        $sanitizedLabels = $constantLabels->sanitizedLabels;
        $labels = $constantLabels->labels;
        $values = $constantLabels->values;
        foreach ($attributes as $label => $value) {
            $sanitizedLabels[] = $this->escapingScheme->escapeName($label);
            $labels[] = $label;
            $values[] = $value;
        }
        foreach ($additionalAttributes as $label => $value) {
            $sanitizedLabels[] = $this->escapingScheme->escapeName($label);
            $labels[] = $label;
            $values[] = $value;
        }
        array_multisort($sanitizedLabels, $labels, $values);

        $prev = '';
        foreach ($sanitizedLabels as $index => $label) {
            $cmp = strcmp($label, $prev);
            if (!$cmp) {
                // Identical name, merge using ';'
                $stream->write(';');
            } else {
                assert($cmp > 0);
                if ($prev !== '') {
                    $stream->write('",');
                }
                if (self::isLegacyLabelName($label)) {
                    $this->writeString($stream, $label);
                } else {
                    $stream->write('"');
                    $this->writeQuoted($stream, $label);
                    $stream->write('"');
                }
                $stream->write('="');
            }
            $this->writeLabelValue($stream, $values[$index]);
            $prev = $label;
        }
        if ($prev !== '') {
            $stream->write('"');
        }
    }

    private static function writeLabelValue(WritableStream $stream, mixed $value): void {
        match (gettype($value)) {
            'double', 'integer' => self::writeNumber($stream, $value),
            'boolean' => $stream->write($value ? 'true' : 'false'),
            'string' => self::writeQuoted($stream, self::isUtf8($value) ? $value : 'data;base64,' . base64_encode($value)),
            'array' => self::writeLabelArray($stream, $value),
            'NULL' => $stream->write('null'),
            default => null,
        };
    }

    private static function writeLabelArray(WritableStream $stream, array $values): void {
        if (array_is_list($values)) {
            self::writeLabelList($stream, $values);
        } else {
            self::writeLabelMap($stream, $values);
        }
    }

    private static function writeLabelMap(WritableStream $stream, array $values): void {
        $stream->write('{');
        $first = true;
        foreach ($values as $key => $value) {
            if ($first) {
                $first = false;
            } else {
                $stream->write(',');
            }

            $stream->write('\"');
            self::writeLabelValue($stream, $key);
            $stream->write('\"');
            if (is_string($value)) {
                $stream->write('\"');
                self::writeLabelValue($stream, $value);
                $stream->write('\"');
            } else {
                self::writeLabelValue($stream, $value);
            }
        }
        $stream->write('}');
    }

    private static function writeLabelList(WritableStream $stream, array $values): void {
        $stream->write('[');
        $first = true;
        foreach ($values as $value) {
            if ($first) {
                $first = false;
            } else {
                $stream->write(',');
            }

            if (is_string($value)) {
                $stream->write('\"');
            }
            self::writeLabelValue($stream, $value);
            if (is_string($value)) {
                $stream->write('\"');
            }
        }
        $stream->write(']');
    }

    private static function writeNumber(WritableStream $stream, float|int $value): void {
        if (!is_finite($value)) {
            $stream->write(match ($value) {
                +INF => '+Inf',
                -INF => '-Inf',
                default => 'NaN',
            });
            return;
        }

        $stream->write(self::renderNumber($value));
    }

    /** Canonical OpenMetrics number: the shortest round-trip digits, in fixed or scientific notation. */
    private static function renderNumber(float|int $value): string {
        if (is_int($value)) {
            return (string) $value;
        }

        $sign = str_starts_with((string) $value, '-') ? '-' : '';

        $magnitude = abs($value);
        for ($precision = 1; $precision <= 17; $precision++) {
            $scientific = sprintf('%.*E', $precision - 1, $magnitude);
            if ((float) $scientific === $magnitude) {
                break;
            }
        }

        [$mantissa, $exponent] = explode('E', $scientific);
        $digits = str_replace('.', '', $mantissa);
        $exponent = (int) $exponent;

        if ($exponent < -4 || $exponent > 5) {
            $mantissa = strlen($digits) === 1 ? $digits : $digits[0] . '.' . substr($digits, 1);

            return $sign . $mantissa . 'e' . sprintf('%+03d', $exponent);
        }

        $point = $exponent + 1;

        return $sign . match (true) {
            $point <= 0 => '0.' . str_repeat('0', -$point) . $digits,
            $point >= strlen($digits) => $digits . str_repeat('0', $point - strlen($digits)) . '.0',
            default => substr($digits, 0, $point) . '.' . substr($digits, $point),
        };
    }

    private static function writeString(WritableStream $stream, string $value): void {
        $stream->write(strtr($value, ['\\' => '\\\\', "\n" => '\n']));
    }

    private static function writeQuoted(WritableStream $stream, string $value): void {
        $stream->write(strtr($value, ['\\' => '\\\\', "\n" => '\n', '"' => '\"']));
    }

    private function jobAttributes(Resource $resource): Traversable {
        if (!$this->jobInfoEnabled) {
            return;
        }

        $serviceName = $resource->attributes->get('service.name') ?? Resource::default()->attributes->get('service.name');
        $serviceNamespace = $resource->attributes->get('service.namespace');

        yield 'job' => $serviceNamespace !== null
            ? $serviceNamespace . '/' . $serviceName
            : $serviceName;
        yield 'instance' => $resource->attributes->get('service.instance.id') ?? '';
    }

    private function constantResourceLabels(Resource $resource): iterable {
        if ($this->resourceConstantLabels) {
            foreach ($resource->attributes as $key => $value) {
                if (($this->resourceConstantLabels)($key)) {
                    yield $key => $value;
                }
            }
        }
        yield from $this->jobAttributes($resource);
    }

    private function constantScopeLabel(InstrumentationScope $scope): iterable {
        if (!$this->scopeInfoEnabled) {
            return;
        }

        yield 'otel_scope_name' => $scope->name;
        if ($scope->version !== null) {
            yield 'otel_scope_version' => $scope->version;
        }
        if ($scope->schemaUrl !== null) {
            yield 'otel_scope_schema_url' => $scope->schemaUrl;
        }
        foreach ($scope->attributes as $key => $attribute) {
            yield 'otel_scope_' . $key => $attribute;
        }
    }

    private static function isLegacyMetricName(string $name): bool {
        return (bool) preg_match('/^[a-zA-Z_:][a-zA-Z0-9_:]*+$/', $name);
    }

    private static function isLegacyLabelName(string $name): bool {
        return (bool) preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*+$/', $name);
    }

    private static function isUtf8(string $value): bool {
        return mb_check_encoding($value, 'UTF-8');
    }
}
