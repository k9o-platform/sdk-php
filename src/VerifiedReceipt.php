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
        public readonly int $riskBp,
        public readonly int $confidenceBp,
        public readonly array $categories,
        public readonly string $calibrationVersion,
        public readonly string $projectId,
        public readonly string $inputSha256,
        public readonly string $issuer,
        public readonly int $issuedAt,
        public readonly int $expiresAt,
        public readonly string $kid,
        /** How many windows the classifier scored (1 when the input fit one window); null for a receipt without the claim. */
        public readonly ?int $windows = null
    ) {}
}
