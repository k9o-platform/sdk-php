<?php

declare(strict_types=1);

namespace K9o;

/**
 * The answer to `rampart->classify`: the verdict fields as the gateway sent them and the signed receipt exactly as
 * received, plus the project id the server reports (`project_id`, null when absent). The verdict fields here are not
 * signed; call `rampart->verify_receipt` and read the verdict from what it returns before relying on them.
 */
final class ClassifyResult
{
    /**
     * @param list<string> $categories
     */
    public function __construct(
        public readonly string $classification,
        public readonly int $risk_score,
        public readonly int $confidence,
        public readonly array $categories,
        public readonly string $calibration_version,
        public readonly string $classification_receipt,
        public readonly ?string $project_id,
        public readonly Meta $meta,
        /** The number of windows scored, when the response carries it (unsigned; the signed value is on the verified receipt). */
        public readonly ?int $windows = null
    ) {}
}
