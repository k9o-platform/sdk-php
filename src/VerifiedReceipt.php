<?php

declare(strict_types=1);

namespace K9o;

/** The verdict read from a receipt whose signature, issuer, project, time window and input digest all checked out. */
final class VerifiedReceipt
{
    /**
     * @param list<string> $categories
     */
    public function __construct(
        public readonly string $classification,
        public readonly int $risk_bp,
        public readonly int $confidence_bp,
        public readonly array $categories,
        public readonly string $calibration_version,
        public readonly string $project_id,
        public readonly string $input_sha256,
        public readonly string $issuer,
        public readonly int $issued_at,
        public readonly int $expires_at,
        public readonly string $kid,
        /** How many windows the classifier scored (1 when the input fit one window); null for a receipt without the claim. */
        public readonly ?int $windows = null
    ) {}
}
