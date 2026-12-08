<?php declare(strict_types=1);
namespace Nevay\OTelSDK\Prometheus\Internal;

use Nevay\OTelSDK\Metrics\Data\Exemplar;

/**
 * @internal
 */
interface ExpositionFormat {

    /**
     * Select the exemplar to attach to a single sample.
     *
     * For samples that cover a value range (histogram buckets) the span of that sample is given, so
     * that the selection is restricted to the exemplars whose value lies inside it; every other
     * sample is selected unbounded.
     *
     * @param iterable<Exemplar> $exemplars
     * @param float|null $lowerBound exclusive lower bound of the sample's value range, `null` if unbounded
     * @param float|null $upperBound inclusive upper bound of the sample's value range, `null` if unbounded
     */
    public function selectExemplar(iterable $exemplars, ?float $lowerBound = null, ?float $upperBound = null): ?Exemplar;

    public function formatTimestamp(int $timestamp): string;

    public function supportsTargetInfo(): bool;

    public function typeSuffix(PrometheusType $type): ?string;

    public function supportsCreated(): bool;
}
