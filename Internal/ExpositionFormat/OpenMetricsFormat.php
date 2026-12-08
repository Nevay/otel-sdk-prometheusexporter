<?php declare(strict_types=1);
namespace Nevay\OTelSDK\Prometheus\Internal\ExpositionFormat;

use Nevay\OTelSDK\Metrics\Data\Exemplar;
use Nevay\OTelSDK\Prometheus\Internal\ExpositionFormat;
use Nevay\OTelSDK\Prometheus\Internal\PrometheusType;
use function abs;
use function intdiv;
use function str_pad;

/**
 * @internal
 */
final class OpenMetricsFormat implements ExpositionFormat {

    private const NANOSECONDS_PER_SECOND = 1_000_000_000;

    /**
     * OpenMetrics 1.0.0, Data Model -> Metric Types -> Histogram: "Each bucket covers the values less and or
     * equal to it, and the value of the exemplar MUST be within this range. Exemplars SHOULD be put
     * into the bucket with the highest value. A bucket MUST NOT have more than one exemplar."
     * https://prometheus.io/docs/specs/om/open_metrics_spec/#data-model -> #metric-types -> #histogram
     * (the identically named Text format -> Metric types -> Histogram sections, #metric-types-1 and
     * #histogram-1, do not contain this sentence).
     *
     * So each bucket is served from its own span `(lowerBound, upperBound]`, the newest exemplar in
     * that span wins, and a bucket whose span contains no exemplar gets none. Outside of a bucket
     * (counter totals, gauges) both bounds are `null`, which leaves the unbounded selection.
     */
    public function selectExemplar(iterable $exemplars, ?float $lowerBound = null, ?float $upperBound = null): ?Exemplar {
        /** @var Exemplar|null $candidate */
        $candidate = null;
        foreach ($exemplars as $exemplar) {
            if ($lowerBound !== null && $exemplar->value <= $lowerBound) {
                continue;
            }
            if ($upperBound !== null && $exemplar->value > $upperBound) {
                continue;
            }
            if (!$candidate || $candidate->timestamp < $exemplar->timestamp) {
                $candidate = $exemplar;
            }
        }

        return $candidate;
    }

    /**
     * OpenMetrics 1.0.0, Data Model -> Data Types -> Timestamps: "Timestamps MUST be Unix Epoch in
     * seconds. Negative timestamps MAY be used.", rendered as an ABNF `realnumber`.
     * https://prometheus.io/docs/specs/om/open_metrics_spec/#data-model -> #data-types -> #timestamps
     *
     * The SDK's clock unit is nanoseconds, so the whole seconds and the exact nanosecond remainder are
     * derived with integer arithmetic. The warning that "Timestamps SHOULD NOT use exponential float
     * rendering for timestamps if nanosecond precision is needed as rendering of a float64 does not have
     * sufficient precision, e.g. 1604676851.123456789." is not part of that section: it is under Text
     * format -> Timestamps, https://prometheus.io/docs/specs/om/open_metrics_spec/#text-format ->
     * #timestamps-1.
     */
    public function formatTimestamp(int $timestamp): string {
        $seconds = intdiv($timestamp, self::NANOSECONDS_PER_SECOND);
        $remainder = $timestamp - $seconds * self::NANOSECONDS_PER_SECOND;
        if ($remainder === 0) {
            return (string) $seconds;
        }

        // `intdiv()` truncates towards zero, so the remainder carries the sign of the timestamp while
        // the rendered integer part must keep its `-0` for a negative sub-second timestamp.
        $integer = $seconds !== 0
            ? (string) $seconds
            : ($timestamp < 0 ? '-0' : '0');

        return $integer . '.' . str_pad((string) abs($remainder), 9, '0', STR_PAD_LEFT);
    }

    public function supportsTargetInfo(): bool {
        return true;
    }

    public function typeSuffix(PrometheusType $type): ?string {
        return null;
    }

    public function supportsCreated(): bool {
        return true;
    }
}
