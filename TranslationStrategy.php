<?php declare(strict_types=1);
namespace Nevay\OTelSDK\Prometheus;

enum TranslationStrategy {

    /**
     * Appends unit and type suffixes (`_total` for counters, `_count`/`_sum`/`_bucket` for histograms, the unit as a suffix).
     *
     * Only media types that ask for underscore-escaped names are negotiated for this strategy, so metric names are escaped for
     * classic Prometheus metric name compatibility.
     */
    case UnderscoreEscapingWithSuffixes;
    /**
     * Does not append unit or type suffixes.
     *
     * Names are escaped the same way as for {@see self::UnderscoreEscapingWithSuffixes}; the strategy only leaves the suffixes off.
     */
    case UnderscoreEscapingWithoutSuffixes;
    /**
     * Appends unit and type suffixes.
     *
     * Media types that allow UTF-8, dots or values in names are negotiated too, so a name is only left as written when the request
     * asks for one of those escaping schemes.
     */
    case NoUTF8EscapingWithSuffixes;
    /**
     * Does not append unit or type suffixes.
     *
     * Media types that allow UTF-8, dots or values in names are negotiated too. Names are not passed through unaltered by this
     * strategy on its own: the escaping scheme is taken from the request's `escaping` parameter and defaults to underscores.
     */
    case NoTranslation;
}
