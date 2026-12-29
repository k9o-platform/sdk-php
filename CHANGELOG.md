# Changelog — k9o/sdk (PHP)

## 1.6.0

### Upgrading from 1.5

- The platform's address is now `api.k9o.dev`. The old address, `api.k9o.io`, has been switched off, so earlier versions cannot connect on their default address: upgrade, or set the base URL to `https://api.k9o.dev` (your organization's own address is `https://<org>.api.k9o.dev`). Change any `k9o.io` address in your configuration, network allow-lists and content security policies too.
- The custody mode `CONFIDENTIAL_WORKLOAD` is called `SKR`. The old name is gone, with no alias.
- A project no longer has a product scope: `productScope` is gone from the project record and from creating and updating a project. Every product can be used in every project.
- Binds Kibo core 2.18.1. A KMS or Vault redirect is refused with `K9O_REDIRECT_REFUSED`. New optional `providerConfig['vaultRedirectAllowOrigins']` (Vault only, unset by default) lists the node origins a redirect may be followed to.
- The PHP API is camelCase: methods, named arguments, public properties, option-array keys and migration descriptors. Rename yours with the tables under "Breaking (PHP names)".
- Upgrade the gateway first or together: the wire JSON is snake_case, this release needs a gateway of the same generation, and the gateway refuses the old camelCase spellings (400 `K9O_RETIRED_WIRE_KEY`).
- A step-up hook returns `proof` as an object (an array with `code`, `jws` or `response`), not a string.
- Anything of yours that reads the step-up challenge reads `scope_set_root`, `min_tier`, `max_age_sec`, `single_use` and `rp_id`.
- Functions deploy to the `sandbox` tier only, and a `bun` deploy of a `.tar` artifact must set `packaging` to `image`.
- The `audit.query` filter for the event type is `type`; the old event type filter is gone.
- Kibo on Linux needs glibc 2.34 or newer on x86-64 (Red Hat Enterprise Linux 9, Ubuntu 22.04, Debian 12) and glibc 2.28 or newer on arm64 (Red Hat Enterprise Linux 8, Ubuntu 20.04, Debian 11). Alpine and other systems without glibc are not supported.
- The gateway answers 400 `unknown_descriptor_key` when a new migration, its `policy` or its `create_table` carries a key it does not know; it used to ignore such keys. A migration takes `version`, `slug`, `up`, `down` and `policy`; `policy` takes `collections` and `buckets`; `create_table` takes `name`, `columns` and `indexes`. If you keep your own notes in a migration file, take them out of new migrations.

### Breaking (names and ids in requests)

- Names and ids are always escaped in request addresses, and a name that is only dots is refused.
- `update()` and `delete()` take one filter, on `id`, and refuse any other filter, `limit`, `cursor` or `count`; a query refuses a second filter on the same column and a filter on a column with a reserved name.

### Breaking (wire names)

- An event-trigger function's payload names the project, the commit time and the delivery id `project_id`, `triggered_at` and `event_id` (before: `projectId`, `triggeredAt`, `eventId`). A function that reads them reads the new names.
- Live stream frames are read with the gateway's snake_case names (`event_type`, `occurred_at`, `event_id`), the names replay answers already use. The old camelCase frames are not read. The SDK's own event names are unchanged, and the platform's keys of an `audit.*` payload (`actor_id`, `actor_kind`, `target_kind`, `target_id` on the wire) are `actorId`, `actorKind`, `targetKind` and `targetId`, live and replayed. Row `values` and your own payloads are untouched.
- A rollup stream reads `cell_key` (still `cellKey` in the SDK) and sends its start position as `?from_sequence=`.
- The `manifest` of `analytics->upload` is sent with `display_name`, `partition_by`, `residency_class` and `storage_target.binding_id`, the spelling of the JSON create body. Its array keys are unchanged.
- The step-up challenge is read, and the `x-k9o-step-up-proof` header is sent, with the gateway's snake_case names (`scope_set_root`, `min_tier`, `max_age_sec`, `single_use`, `rp_id`). The SDK's own names do not change; the old spellings are not read.
- A `query` result's `meta.truncated_by` is read as the gateway sends it.
### Fixed (wire names)

- A step-up refusal that no proof can meet (`context.step_up.unsatisfiable`, or reason `session_required`) is returned at once: the step-up hook is not called, and an authentication migration's export is not sent.
- The approval request is sent as `require_approval`, an upload sends its type as `content_type` and reads `last_modified`, and the raw SQL answer is read as `truncated_by`, `raw_query` and `row_count`, the names the gateway uses. Public names are unchanged.

### Breaking

The gateway's JSON is now snake_case and it refuses the old camelCase spellings (400 `K9O_RETIRED_WIRE_KEY`), so this release needs a gateway of the same generation. The wire change alone renames no method, argument, property or option key (the PHP naming change is listed below); the SDK sends the new names. What changes for your code:

- `data` is the gateway's own answer, so you read `created_at`, `custody_mode`, `next_cursor`, `affected_ids`, `end_user_id` and so on. A pending migration has the fields the gateway sends (`id`, `status`, `queued_at`, `queued_by` and the rest). The fields `vault->status()` fills with `null` when the service leaves them out use the same names.
- `KError` `context` carries the gateway's names (`step_up`, `timeout_seconds`, `resealable_until`, `custody_mode`). Contexts the SDK writes itself are unchanged.
- These arrays now take camelCase keys only, and a key the SDK does not know throws `K9O_INVALID_FIELD_VALUE` before anything is sent: studio workflow and dashboard create and update bodies (including a step's `retry`), the patch of an organization identity provider, a token's scope manifest, `showroomLocale`, and the `storageTarget` and `manifest` of a dataset.
- `realtime->replay`, `audit->tail` and `audit->replay` events keep the names they had.

### Breaking (Kibo credential name)

- The arrays `KiboClientCore` hands an `AppCore` name the credential `kms_credential` (before: `kms_cred`). It matters only if you wrote your own `AppCore`.

### Breaking (PHP names)

The public PHP API is camelCase: methods, named arguments, public properties, option-array keys and migration descriptors. There are no aliases for the old names.

- An option array or migration descriptor holding a key the SDK does not know, the old spellings included, throws `K9O_INVALID_FIELD_VALUE` before anything is sent. A misspelt `notNull` or `gateScope` is no longer sent on or dropped.
- A collection policy takes `endUserAccess` (`own`, `read`, or `null` to remove it) and `endUsers` (`actions` of `insert`, `update`, `delete` and `restore`, each `rule` or `allow` `true`): what end users may read and write in a collection.
- On the wire a reference's `dependsOn` and a collection's `residency` use snake_case keys: `depends_on`, `target_column`, `owner_column`, `cross_border_basis`. The descriptor keys you write are unchanged. Code that builds an already applied migration with `ownerColumn`, `crossBorderBasis` or `dependsOn` now sends other key names than the ones applied, so the gateway refuses it: send only the versions that are not applied yet.
- Migrations: storage rules go under `policy` `buckets` (`policy.storage.buckets` was never read by the gateway and is refused); a collection policy takes `gateScope`; each `up` or `down` entry holds exactly one operation; `columns`, `indexes` and `references` must be lists.
- `compute->llms` parameters take one spelling each: `maxTokens`, `temperature`, `usageType`.
- A custom transport answers `requestId`, `contentType` and `retryAfter`.
- `KError` `context['field']` and `context['option']` name the new spellings. `UrlGrammar::parseApiHost` returns `orgSlug`.

Unchanged: tenant data (record fields, table, column and bucket names, metadata, payloads, encryption context), enum and `reason` values, receipt claim names, environment variables, and the `AppCore` input and output field names, which are the core's own.

Methods: `apply_pending` -> `applyPending`, `assert_secure_base_url` -> `assertSecureBaseUrl`, `audit_org` -> `auditOrg`, `base_url` -> `baseUrl`, `buckets_path` -> `bucketsPath`, `check_output` -> `checkOutput`, `choose_origin` -> `chooseOrigin`, `classify_base_url_transport` -> `classifyBaseUrlTransport`, `classify_redirect` -> `classifyRedirect`, `collection_name` -> `collectionName`, `collection_path` -> `collectionPath`, `collection_surface` -> `collectionSurface`, `compute_delay_ms` -> `computeDelayMs`, `create_bucket` -> `createBucket`, `create_signed_url` -> `createSignedUrl`, `create_users` -> `createUsers`, `dashboard_refresh` -> `dashboardRefresh`, `decode_value` -> `decodeValue`, `delete_bucket` -> `deleteBucket`, `delete_pending` -> `deletePending`, `download_original` -> `downloadOriginal`, `encode_value` -> `encodeValue`, `end_user_devices` -> `endUserDevices`, `from_envelope` -> `fromEnvelope`, `from_error` -> `fromError`, `function_invocations` -> `functionInvocations`, `get_bucket` -> `getBucket`, `hint_count` -> `hintCount`, `invoke_stream` -> `invokeStream`, `is_credential_header` -> `isCredentialHeader`, `is_dot_segment` -> `isDotSegment`, `is_loopback_host` -> `isLoopbackHost`, `is_queued_write` -> `isQueuedWrite`, `is_retryable` -> `isRetryable`, `ledger_signing_keys` -> `ledgerSigningKeys`, `list_buckets` -> `listBuckets`, `list_pending` -> `listPending`, `not_in` -> `notIn`, `opt_in_from_env` -> `optInFromEnv`, `org_path` -> `orgPath`, `origin_for` -> `originFor`, `origin_from_location` -> `originFromLocation`, `parse_api_host` -> `parseApiHost`, `parse_opt_in` -> `parseOptIn`, `path_for` -> `pathFor`, `platform_path` -> `platformPath`, `project_path` -> `projectPath`, `project_slug` -> `projectSlug`, `prompt_sha256` -> `promptSha256`, `query_executed` -> `queryExecuted`, `query_params` -> `queryParams`, `read_config` -> `readConfig`, `reattest_days` -> `reattestDays`, `redirect_refusal` -> `redirectRefusal`, `refresh_token` -> `refreshToken`, `region_query` -> `regionQuery`, `reject_pending` -> `rejectPending`, `require_approval` -> `requireApproval`, `require_project_slug` -> `requireProjectSlug`, `reset_warnings_for_test` -> `resetWarningsForTest`, `resolve_base_url` -> `resolveBaseUrl`, `resolve_location` -> `resolveLocation`, `resolve_opt_in` -> `resolveOptIn`, `reveal_challenge` -> `revealChallenge`, `reveal_header` -> `revealHeader`, `revoke_all_sessions` -> `revokeAllSessions`, `run_now` -> `runNow`, `send_followed` -> `sendFollowed`, `send_following` -> `sendFollowing`, `send_home_region` -> `sendHomeRegion`, `set_hash_parameters` -> `setHashParameters`, `set_key` -> `setKey`, `sign_in` -> `signIn`, `sign_out` -> `signOut`, `sign_up` -> `signUp`, `slice_of` -> `sliceOf`, `step_up` -> `stepUp`, `stream_sse` -> `streamSse`, `strip_credential_headers` -> `stripCredentialHeaders`, `text_search` -> `textSearch`, `translate_named_params` -> `translateNamedParams`, `update_bucket` -> `updateBucket`, `upload_artifact` -> `uploadArtifact`, `upload_secrets` -> `uploadSecrets`, `validate_base_url` -> `validateBaseUrl`, `validate_slug` -> `validateSlug`, `vector_search` -> `vectorSearch`, `verify_receipt` -> `verifyReceipt`, `wants_plain_string` -> `wantsPlainString`, `warn_once` -> `warnOnce`, `workflow_runs` -> `workflowRuns`.

Properties: `allow_insecure_http` -> `allowInsecureHttp`, `api_key` -> `apiKey`, `api_tokens` -> `apiTokens`, `approval_policies` -> `approvalPolicies`, `audit_log` -> `auditLog`, `auth_migrations` -> `authMigrations`, `base_url` -> `baseUrl`, `calibration_version` -> `calibrationVersion`, `classification_receipt` -> `classificationReceipt`, `confidence_bp` -> `confidenceBp`, `content_type` -> `contentType`, `default_headers` -> `defaultHeaders`, `default_llm` -> `defaultLlm`, `default_retry_ms` -> `defaultRetryMs`, `end_users` -> `endUsers`, `expected_key_refs` -> `expectedKeyRefs`, `expires_at` -> `expiresAt`, `has_more` -> `hasMore`, `initial_delay_ms` -> `initialDelayMs`, `input_sha256` -> `inputSha256`, `install_config` -> `installConfig`, `is_initial` -> `isInitial`, `issued_at` -> `issuedAt`, `maker_id` -> `makerId`, `max_age_sec` -> `maxAgeSec`, `max_delay_ms` -> `maxDelayMs`, `max_retries` -> `maxRetries`, `min_tier` -> `minTier`, `next_cursor` -> `nextCursor`, `org_slug` -> `orgSlug`, `project_id` -> `projectId`, `project_slug` -> `projectSlug`, `proposed_payload` -> `proposedPayload`, `reconnect_delay_ms` -> `reconnectDelayMs`, `request_id` -> `requestId`, `retry_after_sec` -> `retryAfterSec`, `retry_config` -> `retryConfig`, `risk_bp` -> `riskBp`, `risk_score` -> `riskScore`, `role_grants` -> `roleGrants`, `rp_id` -> `rpId`, `scope_set_root` -> `scopeSetRoot`, `single_use` -> `singleUse`, `target_record_id` -> `targetRecordId`, `total_count` -> `totalCount`, `total_ms` -> `totalMs`, `truncated_by` -> `truncatedBy`.

Named arguments: `after_audit_event_id` -> `afterAuditEventId`, `allow_insecure_http` -> `allowInsecureHttp`, `api_key` -> `apiKey`, `artifact_key` -> `artifactKey`, `attestation_id` -> `attestationId`, `base_url` -> `baseUrl`, `bundle_id` -> `bundleId`, `calibration_version` -> `calibrationVersion`, `classification_receipt` -> `classificationReceipt`, `confidence_bp` -> `confidenceBp`, `content_type` -> `contentType`, `dashboard_id` -> `dashboardId`, `dataset_slug` -> `datasetSlug`, `default_headers` -> `defaultHeaders`, `delivery_id` -> `deliveryId`, `display_name` -> `displayName`, `editor_mode` -> `editorMode`, `end_user_id` -> `endUserId`, `event_family` -> `eventFamily`, `expected_key_refs` -> `expectedKeyRefs`, `expires_at` -> `expiresAt`, `expires_in` -> `expiresIn`, `extra_headers` -> `extraHeaders`, `first_query` -> `firstQuery`, `follow_cross_origin` -> `followCrossOrigin`, `from_collection` -> `fromCollection`, `from_query` -> `fromQuery`, `from_sequence` -> `fromSequence`, `from_url` -> `fromUrl`, `function_id` -> `functionId`, `function_name` -> `functionName`, `grant_id` -> `grantId`, `has_more` -> `hasMore`, `header_lines` -> `headerLines`, `header_request_id` -> `headerRequestId`, `home_redirect` -> `homeRedirect`, `idle_sec` -> `idleSec`, `initial_delay_ms` -> `initialDelayMs`, `input_sha256` -> `inputSha256`, `interval_seconds` -> `intervalSeconds`, `is_initial` -> `isInitial`, `issued_at` -> `issuedAt`, `key_id` -> `keyId`, `location_origin` -> `locationOrigin`, `maker_id` -> `makerId`, `max_age_sec` -> `maxAgeSec`, `max_bytes` -> `maxBytes`, `max_delay_ms` -> `maxDelayMs`, `max_retries` -> `maxRetries`, `max_tokens` -> `maxTokens`, `min_tier` -> `minTier`, `model_id` -> `modelId`, `model_output` -> `modelOutput`, `new_path` -> `newPath`, `next_cursor` -> `nextCursor`, `non_personal` -> `nonPersonal`, `old_refresh_token` -> `oldRefreshToken`, `on_error` -> `onError`, `opt_in` -> `optIn`, `org_id` -> `orgId`, `org_slug` -> `orgSlug`, `partition_by` -> `partitionBy`, `partition_filter` -> `partitionFilter`, `pending_id` -> `pendingId`, `project_id` -> `projectId`, `project_slug` -> `projectSlug`, `proposed_payload` -> `proposedPayload`, `query_id` -> `queryId`, `query_vector` -> `queryVector`, `reattest_interval_days` -> `reattestIntervalDays`, `refresh_token` -> `refreshToken`, `request_id` -> `requestId`, `residency_class` -> `residencyClass`, `retention_seconds` -> `retentionSeconds`, `retry_after_sec` -> `retryAfterSec`, `retry_config` -> `retryConfig`, `risk_bp` -> `riskBp`, `risk_score` -> `riskScore`, `rollup_id` -> `rollupId`, `rollup_slug` -> `rollupSlug`, `rp_id` -> `rpId`, `run_id` -> `runId`, `schedule_id` -> `scheduleId`, `scope_set_root` -> `scopeSetRoot`, `single_use` -> `singleUse`, `storage_target` -> `storageTarget`, `sub_resource` -> `subResource`, `subject_field` -> `subjectField`, `target_record_id` -> `targetRecordId`, `timeout_seconds` -> `timeoutSeconds`, `to_url` -> `toUrl`, `total_count` -> `totalCount`, `total_ms` -> `totalMs`, `trigger_context` -> `triggerContext`, `trigger_id` -> `triggerId`, `truncated_by` -> `truncatedBy`, `until_sequence` -> `untilSequence`, `untrusted_input` -> `untrustedInput`, `usage_type` -> `usageType`, `window_seconds` -> `windowSeconds`, `wire_value` -> `wireValue`, `workflow_id` -> `workflowId`.

Option and descriptor keys: `action_type` -> `actionType`, `actor_id` -> `actorId`, `actor_kind` -> `actorKind`, `add_column` -> `addColumn`, `add_columns` -> `addColumns`, `add_reference` -> `addReference`, `after_audit_event_id` -> `afterAuditEventId`, `allow_insecure_http` -> `allowInsecureHttp`, `allowed_mime_types` -> `allowedMimeTypes`, `alter_table` -> `alterTable`, `api_key` -> `apiKey`, `attribute_map` -> `attributeMap`, `aws_region` -> `awsRegion`, `base_url` -> `baseUrl`, `blind_indexed` -> `blindIndexed`, `byos_binding_id` -> `byosBindingId`, `catchup_policy` -> `catchupPolicy`, `chunk_index` -> `chunkIndex`, `client_id` -> `clientId`, `clock_skew_sec` -> `clockSkewSec`, `confined_to` -> `confinedTo`, `content_hash` -> `contentHash`, `content_type` -> `contentType`, `create_index` -> `createIndex`, `create_table` -> `createTable`, `credential_role` -> `credentialRole`, `custody_mode` -> `custodyMode`, `data_source` -> `dataSource`, `default_headers` -> `defaultHeaders`, `default_project_region` -> `defaultProjectRegion`, `delete_after_days` -> `deleteAfterDays`, `display_name` -> `displayName`, `drop_column` -> `dropColumn`, `drop_columns` -> `dropColumns`, `drop_index` -> `dropIndex`, `drop_policy` -> `dropPolicy`, `drop_reference` -> `dropReference`, `drop_table` -> `dropTable`, `dry_run` -> `dryRun`, `duration_secs` -> `durationSecs`, `exec_seam_confined` -> `execSeamConfined`, `expected_key_refs` -> `expectedKeyRefs`, `expected_revision` -> `expectedRevision`, `external_ref` -> `externalRef`, `false_branch` -> `falseBranch`, `file_name` -> `fileName`, `file_size_limit` -> `fileSizeLimit`, `from_sequence` -> `fromSequence`, `function_name` -> `functionName`, `gate_scope` -> `gateScope`, `has_header` -> `hasHeader`, `hash_expires_in_days` -> `hashExpiresInDays`, `idempotency_key` -> `idempotencyKey`, `idle_timeout_ms` -> `idleTimeoutMs`, `input_schema` -> `inputSchema`, `jwt_auth_mount` -> `jwtAuthMount`, `key_arn` -> `keyArn`, `key_set` -> `keySet`, `log_ok_invocations` -> `logOkInvocations`, `max_tokens` -> `maxTokens`, `mem_cost` -> `memCost`, `metadata_url` -> `metadataUrl`, `min_score` -> `minScore`, `not_null` -> `notNull`, `not_valid` -> `notValid`, `on_behalf_of` -> `onBehalfOf`, `on_delete` -> `onDelete`, `on_error` -> `onError`, `on_resync` -> `onResync`, `on_update` -> `onUpdate`, `org_slug` -> `orgSlug`, `output_schema` -> `outputSchema`, `password_handling` -> `passwordHandling`, `pinned_only` -> `pinnedOnly`, `primary_key` -> `primaryKey`, `processing_contexts` -> `processingContexts`, `product_scope` -> `productScope`, `project_id` -> `projectId`, `project_slug` -> `projectSlug`, `redirect_uri` -> `redirectUri`, `rename_column` -> `renameColumn`, `role_arn` -> `roleArn`, `rollback_retention_days` -> `rollbackRetentionDays`, `salt_separator` -> `saltSeparator`, `schedule_expression` -> `scheduleExpression`, `schedule_timezone` -> `scheduleTimezone`, `session_name` -> `sessionName`, `showroom_locale` -> `showroomLocale`, `showroom_vertical` -> `showroomVertical`, `signer_key_ref` -> `signerKeyRef`, `soft_delete_retention_days` -> `softDeleteRetentionDays`, `source_id` -> `sourceId`, `step_up` -> `stepUp`, `subject_ids` -> `subjectIds`, `target_id` -> `targetId`, `target_kind` -> `targetKind`, `tenant_id` -> `tenantId`, `timeout_ms` -> `timeoutMs`, `top_k` -> `topK`, `true_branch` -> `trueBranch`, `until_sequence` -> `untilSequence`, `usage_type` -> `usageType`, `validate_reference` -> `validateReference`, `vault_addr` -> `vaultAddr`, `vault_address` -> `vaultAddress`, `widget_type` -> `widgetType`.

### Fixed (model reply streams)

- `compute->llms->invokeStream` throws a `KError` when the gateway ends the stream with an error, with the gateway's code, message and context (for example `K9O_PROMPT_TOO_LONG_FOR_MODEL` or `K9O_LLM_PROVIDER_UNAVAILABLE`). Before, the stream ended as if the reply were complete.
- It does the same, with `K9O_UPSTREAM_UNAVAILABLE`, when the stream closes before the reply is complete. In both cases discard the text received so far.

### Fixed (regional address)

- When your organization or its project is in another region, the gateway answers `421 K9O_WRONG_REGION` with the regional address. The client now remembers that address and, for a call that is safe to repeat (`GET`, `HEAD`, `PUT`, `DELETE`), sends it there once. Any other call fails with `K9O_WRONG_REGION`, and the next one goes to the right address. The address is used only if it is your organization's own regional address, over https; a call that carries a step-up proof is never sent again, and a `421` from an extension, a function, an MCP server or a model is left alone. So is a `421` to the request for the Rampart key set. When the answer gives no address, the call fails with `K9O_WRONG_REGION`: nothing is remembered or sent again.
- A `429` or a `5xx` answer to the regional address lookup is no longer remembered: that call uses the address you configured, and the next one asks again. Before, one such answer kept the client on the short address (`https://<org>.api.<domain>`), where calls with credentials are refused, until a new client was created.

### Added (wrapped-keys download)

- `$k9o->vault->wrappedKeys->download()` streams the file of every key your own key protects (`POST /@<project>/vault/wrapped-keys/download`, step-up by `stepUp` or `stepUpHandoff`), with no retry and no time limit of its own. `->status($downloadId)` reads how the download stands, `WrappedKeysFileChecker` (or `->check()`) reads the bytes chunk by chunk and says `complete`, `incomplete` or `invalid`, and `->compare()` checks the file's digest against the audit record. The file is not signed.
- The wrapped-keys `status()` reads `staged_rows_deleted_at` and `gateway_report`, and `compare()` returns `gatewayReport` (`the gateway reported: ...` or null) beside `result`. It is the gateway's claim, never changes `result` and is never shown as delivered or downloaded; `WrappedKeys::gatewayReportText()` gives the words.
- Wrapped-keys download: the status reads the end reasons `gateway_shutdown`, `subject_erased`, `idle_limit` and `time_limit` and carries `bytes_delivered`; the step-up action is `key_export.zk_download`.
- Wrapped-keys download: the file does not hold protected values. The status counts them in `planned['excluded_protected_values']`, and the platform's own message-bus credentials in `planned['excluded_bus_seeds']`. The project export covers protected values. It may hold them in plain form, so protect that file. On our cloud, this isn't available yet for a project that uses its own key (BYOK or HYOK). A count is missing when the platform does not say; it is never 0 for a number that is not known.

### Security (Rampart receipts)

- `rampart->verifyReceipt` makes its own checks of the Ed25519 key and signature before it calls libsodium, in plain PHP with no new extension. Refused, in this order: a signature that is not 64 bytes, a key that is not 32 bytes, a key that is not the canonical encoding of a curve point, a key of small order (one signature can verify for any message under such a key), an R that is not the canonical encoding of a curve point, and an S that is not below the group order. libsodium 1.0.22 refuses these inputs too, so no answer changes; another libsodium release cannot reopen them. The refusal reasons do not change. The checks take about 10 to 30 ms of CPU time per receipt. The tests run every Wycheproof Ed25519 vector.
- `rampart->verifyReceipt` refuses a receipt whose signature is not spelled in the standard way, with the reason `malformed`, before it looks up a key. The last character of a signature has four spare bits, and the SDK ignored them, so one genuine receipt could be written as 16 different strings that all verified. They carried the same verdict: none was a forgery. Receipts from the gateway use the standard spelling. Padding, white space, `+` and `/` were already refused.

### Security (vault reveal)

- The reveal challenge, the hand-off proof and every header list on the way to the wire (the step-up proof and the API key among them) are `#[\SensitiveParameter]`, so an exception's trace shows them masked even with `zend.exception_ignore_args=Off`.

### Added (change-feed row values and end-user subscriptions)

- `CollectionRow::fromEvent($event)` reads the row of a `collections.*` event: `collection`, `id`, `values` (column names exactly as stored), `sealed`, `changed` and `valuesOmitted`. It returns null for other events. Sealed values are the opaque stored form, never plaintext; `valuesOmitted` `too_large` means read the row by id; `row_deleted` has no values and there are no old values.
- A client built with an end user's access token can `realtime->subscribe` to `collections.*` topics. A refusal at connect (401 `token_in_query`, 403 `end_user_topic`) and an `event: error` frame (`K9O_SESSION_EXPIRED`, `K9O_ACCESS_DENIED`, `K9O_METER_UNAVAILABLE`) throw a `KError` with no reconnect.

### Added (vault reveal step-up)

- `vault->secrets->reveal` takes `stepUp` and `stepUpHandoff`. The reveal now needs a fresh step-up: without a proof the 401 `K9O_STEP_UP_REQUIRED` is thrown with the challenge in `$e->stepUp()`. The hook (the `keys->rotate` hook) is called once and the same GET is sent once more with the same `X-K9O-Reveal-Challenge` and `x-k9o-step-up-proof`; whatever that answers is thrown or returned. The hand-off proof is sent once in `x-k9o-step-up-handoff`; it must match `[A-Za-z0-9_-]{16,512}`, and passing both is refused before any request (`K9O_INVALID_FIELD_VALUE`).

### Added

- Slow extension calls: a call that takes longer than the platform holds a request open goes on as a run, and the method waits for its answer. `extensions->get` takes the options `maxWaitMs`, `runAfterSec`, `onUpdate` and `idempotencyKey`; `extensions->runs` reads, waits for and cancels a run, and `K9o\ExtensionRun` describes it. A call that may write now sends an idempotency key. `functions->invoke` waits in the same way for a function of an installed extension, and takes the same four options.
- Extension bindings for 22 AI agent extensions, beside `paperless`.
- Extension bindings for the `openai`, `anthropic-claude` and `openrouter` connectors: `models.infer` and `models.usage`.
- Extension bindings for 24 connectors and compliance extensions, called through their routes, `<group>.<verb>`: `bigquery-connector`, `databricks-connector`, `figma`, `gdpr-sar-workflow`, `github`, `gitlab`, `hipaa-audit-exporter`, `hubspot`, `infobip`, `jira`, `linear`, `notion`, `pci-dss-scanner`, `sendgrid`, `shopify`, `slack`, `snowflake-connector`, `soc2-evidence-collector`, `stripe`, `telnyx`, `twilio`, `vonage`, `whatsapp`, `zendesk`.
- Extension bindings for `bitbucket` and `vercel`, called through their routes. `sentry` (`issues.get`, `issues.acknowledge`, `issues.resolve`) and `woocommerce` (records, orders, products, variations, customers, coupons, payment gateways, store settings and sync) now have route methods beside their functions. WooCommerce has no refund method yet.
- Extension bindings for 12 extensions you call through their functions, `functions.<name>`: `aws-ses`, `cloudflare-r2`, `mailchimp`, `mailgun`, `mixpanel`, `opentelemetry-exporter`, `postmark`, `resend`, `segment`, `sentry`, `serpapi`, `woocommerce`.
- Extension calls: `$k9o->extensions->get($slug)` returns the handle for one extension, `$handle-><group>()-><verb>(...)` for its routes and `$handle->functions()-><name>($payload)` for its functions. A route goes to `/@<project>/extensions/<slug>/api<path>` with the client's credential; path parameters are single encoded segments and `.`/`..` are refused; every redirect is refused (`K9O_REDIRECT_REFUSED`); nothing is retried. The Paperless 1.2.5 binding (fifteen routes, `submissions.list` and `submissions.delete` among them) is included.
- `functions->deploy` takes `packaging` (`bundle` or `image`, the last argument), sent as the `packaging` field only when set. `functions->uploadArtifact($bytes, 'bundle')` uploads one JavaScript file (the output of `bun build --target=bun --outfile`) as `application/javascript`; `$kind` now defaults to `tar`, and the media types are accepted as kinds. An empty bundle or one over 32 MiB (`Functions::BUNDLE_MAX_BYTES`) throws `K9O_INVALID_FIELD_VALUE` before any request. A `bun` deploy of a `.tar` artifact must now pass `packaging: 'image'`: the gateway defaults `bun` to `bundle` and refuses a `.tar` key without it.
- `projects->mode->get()` (`GET /@<slug>/settings/mode`) reads whether the project is `test` or `live`; `data` is `['mode' => ...]`. It needs a bound `projectSlug` and sends nothing without one. A person changes the mode in the Console, one way from test to live; the SDK cannot set it, so there is no setter.
- `messaging->endUserDevices($endUserId)` (`GET /@<slug>/messaging/end-users/<id>/devices`, operator key): how many push devices an end user has, in total and by platform (`data` is `end_user_id`, `count`, `platforms`); it never carries a device id or a token. An empty id, one over 67 characters, `.`, `..` or a `%2e` spelling of either throws `K9O_INVALID_FIELD_VALUE` (reasons `required`, `too_long`, `dot_segment`) before anything is sent, and the value is not echoed. The route answers only at the project's home region; the client follows its `308` once, with the token, only to a regional gateway host of the same organization over https for the same path and query, and refuses any other redirect with `K9O_REDIRECT_REFUSED`.
- `functions->list` takes a `$module` filter (the fourth argument), sent as the `module` query parameter.
- Fourteen gateway operations: `authMigrations` (`create`, `get`, `createUsers`, `setHashParameters`, `uploadSecrets`, `rollback`, `finalize`, `end`), `extensions->installConfig` (`list`, `set`, `get`, `setKey`), `extensions->readConfig()` and `extensions->erasure->matches()`. Hash parameters and the vendor export travel only in a request body; a signer key given in clear instead of its `kibo://` reference, an out-of-range parameter, an unknown field, or an upload that is not `.csv` or `.json`, is empty or is over 50 MB is refused with `K9O_INVALID_FIELD_VALUE` before anything is sent, and the error names the field, never the value. The upload part is always named `export.csv` or `export.json`. `uploadSecrets` and `rollback` use the same `stepUp` hook as `keys->rotate`.
- `K9oClient::create(['allowInsecureHttp' => ...])`: a plain `http://` base URL to a host that is not loopback is refused with `K9O_INVALID_BASE_URL` when the client is built, unless the caller opts in with `allowInsecureHttp => true` or `K9O_ALLOW_INSECURE_HTTP=1` (or `true`). Loopback is `localhost`, `127.0.0.1`, `[::1]` and `*.localhost`. With the opt-in, one warning per process per host goes to standard error. An explicit `false` wins over the environment.
- The client follows redirects itself: a redirect from `https` to `http` or to plain http off loopback is refused, a redirect to another origin drops the `Authorization`, DPoP, API-key, cookie and `x-k9o-*` headers, and a body is never sent to another origin. A refused redirect throws `K9O_REDIRECT_REFUSED`.
- A Vault address given to `KiboClientCore`, and the Rampart key set the SDK fetches, never take the opt-in: each needs `https://` for any host that is not loopback and is refused with `K9O_INVALID_BASE_URL` otherwise, the key set also refuses a redirect to another origin or to plain http. Keys you pass yourself need no fetch.
- Five read-only calls: `vault->status()` (`GET /@<slug>/vault`), `vault->ledgerSigningKeys()` (`GET /@<slug>/vault/ledger-signing-key`), `custody->trust()` (`GET /@<slug>/vault/custody-trust`), `exit->attestations->list()` and `exit->attestations->get($id)` (`GET /@<slug>/exit/attestations[/<id>]`). `vault->status()` reads a field the service leaves out as null; a missing `keys` reads as an empty list, and so does a non-list attestations answer; `get` refuses an empty id before sending (`K9O_INVALID_FIELD_VALUE`). The `exit` namespace is the class `K9o\ExitSurface`, because `Exit` is reserved in PHP. `vault->status()` needs a person's sign-in: service, workload and `tok_` tokens, extensions, end users and delegated callers are refused. Its `byok_ref` is `provider`, `region` and the key fingerprint (`null` unless the caller is an administrator or auditor), its `hyok_ref` is `provider` and the cluster id, and its last completed job has `job_id`, `completed_at` and `to_mode`. Any field inside these objects can be null.
- `query($sql, $params, $limit, $timeoutSeconds)`: the row cap (1 to 10000, gateway default 1000) and the run-time cap in seconds (gateway default 60), sent as body fields only when set; the gateway answers an out-of-range value with 400 `K9O_INVALID_FIELD_VALUE`. The result's `meta` gains `limit`, `truncated` and `truncatedBy` (`"rows"` or `"bytes"`, `null` unless truncated). A timeout is 504 `K9O_QUERY_TIMEOUT` as an ordinary `KError`, `context['timeout_seconds']` set.

- `authMigrations->uploadSecrets` with a `stepUp` hook asks for the step-up challenge with the same request sent without the file, then sends the export once with the proof: the vendor export no longer travels twice. If that first request answers anything but a challenge, the export is sent once, without a proof, and the answer is returned or thrown.
- `authMigrations->create` and `createUsers` (the input and each entry of `users`) refuse an unknown field with `K9O_INVALID_FIELD_VALUE` (reason `unknown_field`) before sending; the field is not named in the error.

### Changed

- A 502 whose `context.reason` is `kibo_rejected` is no longer retried: the key service refused the call, so sending it again gives the same answer.
- Rampart receipts: verifies `k9o.rampart.classify.v3` with snake_case claims (`input_sha256`, `risk_bp`, `confidence_bp`, `project_id`, `calibration_version`). The camelCase `.v2` typ, the `.v1` typ and a receipt that carries camelCase claim names instead are refused.
- `org->auditLog->query` takes the project audit log's filter array (`type`, `actorId`, `actorKind`, `outcome`, `targetKind`, `targetId`, `after`, `before`, `limit`, `cursor`); the `(type, limit)` form is gone.
- `audit->query` keys are `type` (a literal prefix), `actorId`, `actorKind`, `outcome`, `targetKind`, `targetId`, `after`, `before`, `limit` and `cursor`; `event_type` throws as an unknown key.
- Functions run in the sandbox tier only: `functions->deploy` throws `K9O_INVALID_FIELD_VALUE` (`context.field` `tier`) before any request for a `$tier` other than `sandbox`, `gateway` included. `uploadArtifact` throws for `wasm`. The gateway refuses both as well.
- Step-up proof is an object, as the gateway reads it: the `proof` a `stepUp` callable returns is a non-empty associative array, `['jws' => ...]` for dpop, `['response' => ...]` for webauthn, `['code' => ...]` for an OTP. A string is refused with `K9O_INVALID_FIELD_VALUE` before any request.
- Step-up: `mtls` is no longer a proof method (documentation only, no code change).
- `storage->deleteBucket($name)` no longer takes `$empty`. The gateway refuses a bucket that still holds objects (409 `bucket_not_empty`) and has no purge option; delete the objects first. The result carries `triggers_dropped`, not `objectsDeleted`.
- The doc comment on `deploy`'s `runtime` names the eight labels the deploy API accepts (`bun`, `rust`, `go`, `tinygo`, `zig`, `assemblyscript`, `c`, `cpp`); any other value is refused with 400 `K9O_INVALID_FIELD_VALUE`. Only `bun` can be deployed; the gateway refuses a deploy under any of the other labels. No code change.
- `Compute::LLM_MODEL_IDS` is removed. The gateway decides which models exist and retires them, so a fixed list in the SDK went stale; read the ids from `llms.list()` (the `id` field).
- The documentation of `compute->llms->list()` and `read()` describes the model the gateway sends: `id`, `provider`, `provider_class`, `modality`, `invocable`, `reason`, `price_in`, `price_out` and `price_unit`; the per-million cost fields it named are not sent by the gateway.
- `realtime->subscribe` throws a `KError` with the gateway's code when the gateway ends the stream with `event: error` (a filter that timed out, a column that became reveal-gated). The events before it are yielded and the generator does not reconnect. The metadata, rollups and audit feeds read the same way.
- The `$filter` of `realtime->subscribe` is documented as the `/data` filter without `or`: a bare value is `eq`, `null` is `is null`, an operator array is ANDed, and `['not' => [...]]` negates one column. The gateway refuses an unknown, protected or reveal-gated column with 400 `K9O_INVALID_FILTER` before the stream opens.

### Fixed (role grants filter)

- `endUsers->roleGrants->list()` sends the end user filter as `end_user_id`, the name the gateway reads.

### Fixed

- Ending one of your own sessions (`me->sessions->revoke`) now works; it was refused as not implemented.
- `audit->tail` and `audit->replay` read the audit event the gateway sends (`id`, `actor_kind`, `ts`); they dropped every event.

### Documented

- A `transport` closure on `HttpClientConfig` must return a 3xx answer as it is: the SDK cannot turn following off inside a closure or see where its answer came from.

## 1.5.2

### Changed

- `K9O_TIER_FEATURE_GATED` is no longer documented as an error to expect: the platform no longer gates features by plan.
- The `tierGating` option is removed from sign-in provider creation; the platform no longer gates features by plan.
- README: Architecture at a glance, illustrations, and the package table lists only the packages for that SDK.

## 1.5.0

### Changed

- `KError->request_id` is filled from the gateway's `x-k9o-request-id` response header (any case) when the error body carries no `requestId`; a body value still wins. It was always `null` for gateway errors. This covers the request path, downloads, SSE stream opens, the event connection and the Rampart key feed.
- A request may take 120 seconds (was 30) and a connection 10, as in the Python SDK, so a long call such as Rampart `classify` on a long input is not cut off.

### Added

- `approvals->comments->add($pendingId, $body, $visibility)` and `approvals->comments->list($pendingId, $limit, $cursor)`: comments on a pending change. `$body` is plain text of 1 to 4000 characters and `$visibility` is `everyone` or `approvers_only`, fixed when posted; arguments are checked before sending (`K9O_INVALID_FIELD_VALUE`). `list` returns the comments the caller may see, oldest first, 1 to 200 per page, with `meta->cursor->next` as the next `$cursor`. Posting needs a session. Gateway refusals arrive as `KError`: `K9O_APPROVAL_COMMENT_NOT_ELIGIBLE`, `K9O_APPROVAL_COMMENT_CLOSED`, `K9O_INVALID_FIELD_VALUE`, `K9O_NOT_FOUND`, `K9O_RBAC_DENY`.
- A response that carries its page cursor as `next_cursor` beside `data` now also reads as `meta->cursor->next`.
- `realtime->replay($topic, $options)`: the catch-up read for a realtime topic (`POST /@<project>/realtime/replay`), one page per call as `RealtimeReplayPage` (`events` in the shape `subscribe` yields, `next_cursor`, `has_more`, `resync`). Options `from_sequence`, `until_sequence`, `limit` (1 to 10000) and `after_audit_event_id` (audit topics) are checked before sending (`K9O_INVALID_FIELD_VALUE`). Stored events exist for `audit.project.*` topics; any other topic answers no events and `resync` `reread-source`. `audit->replay` is unchanged.
- `K9o\FfiAppCore`: an `AppCore` that loads the Kibo core's native library (zk-bundle-v2.16.3 or later) through PHP's FFI extension, for `KiboClientCore`. It reads and writes the core's byte layout for `appCryptoSeal`, `appCryptoOpen`, `acquireKmsCredential` and `coreCapabilities` and turns the core's errors into `"<CODE>: <detail>"`. The SDK loads without `ext-ffi` or the library; the class throws `KIBO_WASM_ERROR` when used without them. Tested against the real 2.16.3 core: `coreCapabilities` lists `expected_key_refs`, and seal calls for AWS, GCP, Azure and Vault with placeholder credentials reach the provider and are refused with `UPSTREAM_KMS_ERROR`.
- In a Vault `federation` for `KiboClientCore`, the field is `jwt_auth_mount` (the JWT auth mount: the name Vault serves the JWT login under, `jwt` for `auth/jwt`, not the transit mount) and it is required. The adapter hands it to the core as the core's own `mount` field.
- `gate->sign_in` asks the project which region holds the email first (`POST /@<project>/gate/locate`, the email only, no credential) and sends the password to that region's host. The located host is used only if it is `https`, has no userinfo, port, path, query or fragment, and is your own org, gateway family and apex with the region code added or swapped in; otherwise the base URL is used. The answer is never cached; `refresh_token` and `sign_out` go to the host that issued the session, from a bounded in-memory hint. If the locate step answers 404, the base URL is used. A 429 `K9O_RATE_LIMITED` or 503 `K9O_GATE_REGION_UNAVAILABLE` from that step is thrown as `KError`, nothing else is sent, and the call is safe to retry.
- `KiboClientCore`: a call whose own `expectedKeyRefs` does not contain the configured key is refused per item with `K9O_CRYPTO_UNEXPECTED_KEY` before the federated token is fetched and before the cloud exchange.
- `crypto->mode()` and `crypto->mode($crypt)` return the gateway's `route` (`"client"` or `"server"`) as `CryptoMode::$route`, `null` on older gateways or for an unknown value; follow it, not `custodyMode`.
- The custody check before each `encrypt` names the crypt (`GET /crypto/mode?crypt=<crypt>`), so a personal access token or workload policy scoped to named crypts can encrypt. `mode()` sends no query.
- `crypto->mode(?string $crypt = null)`: an optional crypt for the public mode read (`GET /crypto/mode?crypt=<crypt>`); the crypt is checked before sending (`K9O_INVALID_FIELD_VALUE`), and `mode()` is unchanged.
- `encrypt` follows the `route` in the project's mode answer. On BYOK or HYOK, only an explicit route `server` sends plaintext to the server (it needs an epoch); a missing route means your client core. A route that is neither `server` nor `client` is refused with `K9O_CRYPTO_CUSTODY_UNKNOWN` and nothing is sent. The mode is read before every `encrypt`. `crypto->mode()` is unchanged.
- `crypto->crypts`: the crypt registry. `list()` returns a list of `CryptoCrypt` (`name`, `status` `active` or `retired`, `createdAt`, `retiredAt` or `null`), `create($name)` registers a crypt (sends only `name`) and `retire($name)` retires one (no body). A bad name is refused before sending (`K9O_INVALID_FIELD_VALUE`, field `name`); an answer with an unknown status or a missing field throws `K9O_INTERNAL_ERROR`. Gateway refusals (`K9O_CRYPT_ALREADY_EXISTS`, `K9O_CRYPT_LIMIT_EXCEEDED`, `K9O_CRYPT_RETIRED`, `K9O_CRYPT_NOT_FOUND`, `K9O_ACCESS_DENIED`, `K9O_IAM_POLICY_DENIED`, `K9O_RBAC_DENY`) arrive as `KError`. Needs `crypto:manage_crypts` (project admins by default); a personal access token is refused on `retire`. A retired or unregistered name only makes `encrypt` refuse it: `decrypt` and `rewrap` never read the registry.
- `crypto->federatedToken($crypt, $op)`: ask for a short-lived RS256 token (valid for at most 15 minutes) for one crypt and one operation (`encrypt`, `decrypt` or `rewrap`), returned as `CryptoFederatedToken` (`token`, `expiresAt`, `issuer`, `subject`, `audience`, `kid`). `crypt` and `op` are checked before sending (`K9O_INVALID_FIELD_VALUE`); the call is never retried; a response without any of the six fields throws `K9O_INTERNAL_ERROR`. The token shows as `[redacted]` in `var_dump` and `print_r`.
- `K9o\KiboClientCore`: the client core for `$client->crypto` on a BYOK or HYOK project. It opens and seals on this machine against your own KMS: federated token (fetched on every call), `acquireKmsCredential` against your cloud, then `appCryptoSeal` or `appCryptoOpen`. It runs through an injected `K9o\AppCore` (`appCryptoSeal`, `appCryptoOpen`, `acquireKmsCredential`, `coreCapabilities`, arrays mirroring the `kibo-kms-rest-ffi` types; an implementation of your own satisfies it, or use `K9o\FfiAppCore` below).
  `expectedKeyRefs` is required and non-empty, and the configured key must match it; an empty pin passed per call is refused before any network call. The core must list `expected_key_refs` in `coreCapabilities()` or the call throws `K9O_CRYPTO_KEY_PIN_UNENFORCED` before any token is fetched; a core missing a function throws `KIBO_WASM_ERROR`. Key, provider, region, role and endpoint come from your configuration only: a token response naming another `provider` or `projectId` is refused with `K9O_INVALID_FIELD_VALUE` and nothing is exchanged. The exchange has a deadline (`exchangeDeadlineMs`, default 30000) passed to the core as `timeout_ms`; a core-reported timeout, or one that returns late, is `KIBO_EXCHANGE_TIMEOUT`. The credential is cached per crypt, operation and subject until 60 s before it expires. Item failures carry the core's code (`UPSTREAM_KMS_ERROR` is your own KMS); no token or credential appears in a message or a dump.
- `CryptoFederatedToken` gains nullable `provider` and `projectId`, decoded when the gateway sends them (`null` otherwise).
- `rampart` namespace: `classify($input, $label)` (advisory verdict, the signed receipt as received, and the `project_id` the server reports), `jwks()` (the public receipt key feed: `keys` and the deployment's `issuer`) and `verify_receipt($receipt, $input, $options)`.
  `verify_receipt` takes a `classify` result or a bare receipt string and checks the key by `kid`, EdDSA, `typ`, the Ed25519 signature, the issuer (from the key feed, or the `issuer` option), the project (the `project_id` option, else the one the `classify` result carries; a bare receipt with neither is refused as `project_unknown`), the time window (60 s skew) and the input digest, and throws `RampartRefusal` (a `KError`) with a `reason` on any failure.
  The input is canonicalised with the platform's profile (keys sorted by UTF-8 byte order, integers only up to 2^53 - 1), so an input with a fractional number cannot be classified or verified.
  It needs `ext-sodium`, now listed in `require`.
  A long input is scored in overlapping windows and the highest injection score decides; past 16 windows (about 6,000 tokens) the answer is 413 `K9O_RAMPART_INPUT_TOO_LONG` with no verdict, and 503 `K9O_RAMPART_CLASSIFIER_UNAVAILABLE` still means the classifier could not answer. The thresholds (calibration `rampart-launch-v1`) are a starting calibration and may move; a change is a new `calibration_version`.
- `rampart`: the receipt gains an integer `windows` claim (windows scored, 1 when the input fits one). `verify_receipt` returns it as `$verdict->windows` (`null` for a receipt without the claim) and ignores any claim it does not know; `ClassifyResult` carries `windows` when the response has it. 413 `K9O_RAMPART_INPUT_TOO_LONG` arrives as a `KError`, never a verdict.
- `analytics` namespace for datasets: `list`, `query`, `create`, `get`, `delete`, `read`, `write`, `upload`, `download_original` and `materialize`, plus `analytics->rollups` and `analytics->schedules` with `create`, `list`, `delete` and `reattest`. `rollups` namespace: `list`, `read` and `subscribe` (closed cells over SSE, same reconnecting reader as `realtime->subscribe`).
  `reattest` is for people only: a service, workload or extension token gets 403 `K9O_RBAC_DENY` (`reason: human_only`). A rollup or schedule that is not re-attested within its 7 to 365 days pauses.
- `keys` namespace: `list`, `get` and `rotate` for the project's encryption keys (metadata only). `rotate` needs a step-up proof; 401 `K9O_STEP_UP_REQUIRED`, 409 `K9O_STATE_CONFLICT` and 429 `K9O_RATE_LIMITED` (at most 3 per rolling 24 hours) arrive as `KError`.
- `audit->tail($options)`: the project's audit log live (`auditEventId`, `type`, `actorType`, `occurredAt`, `outcome`, read from the frame's `payload`, plus the frame's `eventId`), with `types`, reconnect by `Last-Event-ID` (the frame's own id, not the audit event id), duplicate drop and idle timeout. On a `replay-ledger` resync it catches up through the new `audit->replay($topic, $after_audit_event_id, $from_sequence, $limit, $until_sequence)`, which returns a page (`events` with `sequence`, `next_cursor`, `has_more`), paging while `has_more`, and continues. After a resync the tail reconnects fresh first, then replays, then merges (each event once, nothing lost); a new connection starts at the live head and may re-send the last few seconds of events (use `audit->replay` for history); `audit->replay` sends `limit` 1000 when none is given and refuses a limit outside 1 to 10000.
- `rollups->subscribe` yields the cell in the frame's `payload` (`cellKey`, `bucket`, `dims`, `final`, `measures`) with `eventId`, and a `suppressed` flag (`status` `suppressed`, `reason` `cohort_below_k`); a `reread-source` resync reaches `on_resync`.
- `keys->rotate($key_id, ['step_up' => callable])`: on a 401 `K9O_STEP_UP_REQUIRED` the callable gets the `StepUpChallenge`, the HTTP method and the URL and returns `['method', 'proof']`; the SDK repeats the request once with `x-k9o-step-up-proof`. Without the callable the challenge is on `$e->step_up()`. `keys->list` is unpaged and exposes no `nextCursor`.
- `rampart->classify` refuses an `input` that is not an object with `K9O_INVALID_FIELD_VALUE` before sending.
- `crypto` namespace: `encrypt`, `decrypt` and `rewrap` for server-side encryption under the project's key (batches of up to 100 items, 64 KiB per item, 1 MiB per call, no automatic retry). `encrypt` checks the project's custody mode on every call (`crypto->mode()` returns `custodyMode` and `epoch`) and sends the epoch with the request; BYOK and HYOK projects use a client core registered with `useClientCore` (`K9o\CryptoClientCore`), or get 501 `K9O_ZK_CLIENT_CORE_UNAVAILABLE` with nothing sent. `decrypt` and `rewrap` try the platform first and reroute to the client core on a 409 `K9O_ZK_STORE_FLOW_REQUIRED` with route `client`. The gateway route is not live yet; a 404 is expected today.
- `expected_key_refs` client option: a non-empty list of cloud key identifiers (no spaces, no `*`; otherwise `K9O_INVALID_FIELD_VALUE`). The `crypto` router passes it to the registered `CryptoClientCore` on every `encrypt`, `decrypt` and `rewrap`, as a new trailing `array $options = []` parameter (key `expectedKeyRefs`, present only when set); the core must refuse any other key before using a token or making a network call, and declares that it does by implementing the new `EnforcesExpectedKeyRefs` interface; with the option set and no declaration the call throws `K9O_CRYPTO_KEY_PIN_UNENFORCED` before the core is called. `Crypto::keyRefMatches($keyRef, $expected, $provider)` compares by the named provider's rule (`$provider` is required, one of `aws`, `gcp`, `azure`, `vault`; nothing is inferred from the reference) (AWS whole reference; GCP without the version; Azure the first five parts in lower case; Vault `<path>/<key>` without `:<version>`), with `Crypto::PROVIDER_*` constants. BYOK and HYOK only.
- `KError::$retry_after_sec` also reads the `Retry-After` header when the error body carries no `retryAfterSec`.
- `Moat`: a local module (no network, no client) that pins the system prompt, refuses role and system markers, checks input and output against a JSON Schema subset, and runs an optional PII filter. Refusals are `MoatRefusal`; `prompt_sha256()` hashes the pinned prompt.
  Marker matching normalises first (NFKC, combining marks ignored, default-ignorable characters removed, a small set of Cyrillic and Greek look-alikes of the marker letters read as the Latin letter, case-folded, horizontal whitespace collapsed, line breaks kept), and it needs `ext-intl` and `ext-mbstring` (`new Moat` throws `MoatSchemaError` without them).
- `Jcs::canonicalize()`: canonical JSON under the platform's code-point profile (keys sorted by UTF-8 byte order, integers only).
- `$response->meta->project_id`: `meta.projectId` when the server sends it.
- `KError::$retry_after_sec`: the `retryAfterSec` number from an error's `recommendation` object, or `null`. It is only a field; retries are unchanged.
- `require_approval()` on single-record writes: `from($c)->require_approval()->insert($record)`, and chained on `update()` and `delete()`. It sends `?requireApproval=true`.
  `QueuedChange::is_queued_write($result)` tells a queued change (HTTP 202) from a write an `auto_approve` policy applied; `QueuedChange::from_envelope($result)` reads the queued change.
- `functions->triggers`: `list`, `create`, `update` and `delete` for event triggers.
- `schedules` namespace: `list`, `get`, `create`, `update`, `delete`, `runs` and `run_now`.
- `vectors` namespace: `nearest($collection, $query_vector, ['top_k' => ..., 'min_score' => ..., 'metric' => ..., 'filters' => ...])` and `upsert($collection, $rows)` for collections of your own embeddings.
  The vector is sent in the request body (up to 16000 numbers, 1 to 1000 rows per upsert). A collection name must start with `_`.
  The SDK checks the name, the vector length and numbers, `top_k`, `metric` and the row count before sending.
- `metadata` namespace: `filter`, `set`, `search`, `vectors->nearest`, `subscribe`, and `index->get` / `index->declare` for the columns you declare on a collection.
  Column names in `where`, `search` and `nearest` get the `metadata.` prefix when you leave it out; `set` writes declared columns only. `subscribe` uses the same reconnecting reader as
  `realtime->subscribe` (events carry the record id only) and takes `from_sequence`. The SDK checks the surface grammar, limits, cursor rule and the 64-column limit before sending.
  Gateway codes such as `K9O_METADATA_FIELD_NOT_INDEXED`, `K9O_UNKNOWN_SURFACE` and `K9O_QUERY_RESULT_TOO_LARGE` arrive as `KError`.
- `end_users` namespace: `list` and `get`, plus `end_users->role_grants` with `list`, `grant` and `revoke`.
- `approvals->list($status, $limit, $cursor)` pages the queue: pass `meta->cursor->next` of a page as `$cursor` of the next (null on the last page).
- `approvals->bulk` returns `data['failed']`, a list of `id`, `code` and `reason` for rows it could not decide (empty when none). The call is HTTP 200 even when rows fail.
- `custody->status()`: the project's key custody (`mode`, `attached`, `provider`, `lastJob` and, for an HSM, `hsm`). Read-only; project admins and auditors.
- Events from `realtime->subscribe` carry `eventId`.
- `$response->meta->approval` carries `meta.approval.status` on a queued write.
- README: what an event-trigger function receives (the JSON payload, redaction, `triggeredAt`, and deduping on `eventId`).

### Fixed

- `realtime->subscribe`, `metadata->subscribe` and `rollups->subscribe` no longer reconnect forever when a connection opens with a `resync` frame. A fresh connection (no `Last-Event-ID` and no `from_sequence`) opens with an informational `resync` that carries the live head, and its events follow on the same connection; the opening frame is now skipped without calling `on_resync` or reconnecting, so events arrive. A `resync` after an event, on a resumed connection, or on a connection sent with `from_sequence` is still a lost position: `on_resync` is called and the next connection starts fresh.
- `realtime->subscribe` keeps the change feed going. When a stream ends or fails it reconnects with `Last-Event-ID` set to the last `eventId`; a 4xx answer is thrown once and a 5xx answer or network failure is retried with a growing delay (at most 30 seconds). Events resent on reconnect are dropped by `eventId`, heartbeat comments are ignored, and a connection silent for 45 seconds is reopened. A `resync` frame is not yielded: it calls the new `on_resync` option (`['reason' => ..., 'action' => ...]`) and the feed continues on a fresh connection without `Last-Event-ID`. Delivery is at-least-once.
- `vector_search` on the select builder sends the embedding in the request body, so real embeddings work; a long embedding in the URL was refused.
- An error whose `recommendation` is an object (for example `{"action": "..."}`) no longer escapes as a `TypeError`. It is thrown as a `KError` with its code, message, status and context, and `recommendation` holds the object's `action` (else `note`) as text. Any other JSON type in the field gives `null`.

## 1.4.0 — 2026-10-26

### Added

- `query($sql, $params)`: one read-only SQL statement; a list binds `$1, $2, ...`, an array with string keys binds `:name` placeholders.
- `search($collection, column: ..., q: ...)`: full-text search over one column, plus `text_search` and `vector_search` on `select()`.
- `ai.generate`: text generation from a prompt (verb sugar over `compute.llms.invoke`; `model` defaults to the org's default LLM).
- `streams` namespace for user data streams: `create`, `list`, `get`, `delete`, `publish`, `replay` and `subscribe`.
  `subscribe` tails live events over SSE and reconnects from the last sequence when the server closes the connection.

- `approvals` namespace for the pending-change queue: `list`, `get`, `approve`, `reject` and `bulk`.
- `approval_policies` namespace: `list`, `create` and `delete`.
- `schema->collections->list`: the project's collections with row counts and last migration, paged by cursor.

### Changed

- The README description now covers streams and realtime, and the platform overview moved to an "About Kilimanjaro" appendix.
- Function deploy examples use the sandbox tier.

## 1.3.0 — 2026-10-26

Every method now matches the gateway.

### Changed

- `projects->create` takes `$display_name` and an options array (`slug`, `region`, `custody_mode`, ...);
  `projects->get` and `update` use the projects routes.
- `functions->deploy` takes `name`, `runtime`, `tier` (`gateway` or `sandbox`), `artifact_key`, `version` and `description`.
  Inline code is gone.
- `functions->invoke` sends the payload as `{payload}`.
- `policies->create`, `update` and `validate` take a `policy` document (plus optional `rules`, `editor_mode`);
  `policies->list` takes only `status`.
- `audit->query` filters are `event_type`, `actor_id`, `after`, `before`, `limit` and `cursor`; unknown keys throw.
- Org roles, identity providers and default model use the current routes; `smtp->set` uses `password_ref` and `from_address`;
  `smtp->test` takes `to` and `subject`.
- `me->api_tokens->create` takes `label` and `scope_manifest` (and `ttl_seconds`); `me->sessions->revoke` and `revoke_all` use new routes.
- `compute->llms->invoke` settings are sent flat, and the result has `content` and `usage`.
- `studio->workflows->trigger` sends the context as `triggerContext`.
- `gate->sign_out` requires the refresh token.
- The API host comes from the base URL: any `<org>.api.<apex>` host works and no apex is hardcoded.
  `https://api.k9o.io` is only the default.

### Removed

- `gate->verify_session`, `gate->hosted`, `realtime->replay` and `realtime->subscribe_poll`.
- `me->notifications`, `me->audit_log` and `me->data_export`.
- `org->groups->create`, `org->groups->delete`, `org->members->get` and `org->smtp->get`.

### Added

- `functions->upload_artifact($bytes, $kind)` uploads a build and returns the `artifactKey` for `deploy`.
- `UrlGrammar::parse_api_host` reads the org, region and apex from any gateway host.
- A contract test checks every method against the gateway's API description.

## 1.2.0 — 2026-10-25

- The README now introduces the Kilimanjaro building blocks (Keep, Pulse, Gate, Kibo). No change to the public API.

## 1.1.1 — 2026-10-25

- Documentation links corrected: the documentation hub is https://docs.kilimanjaro.dev, with the website, platform API and console listed in a Links section. Package metadata points at the same places.

## 1.1.0 — 2026-10-25

- Documentation rewritten with runnable examples and expected output; internal cross-references removed from the published sources. No change to the public API.
- Fixed: boolean filter values are sent as `true` / `false`. `eq('done', false)` previously sent an empty string.
- Error text for `update()` / `delete()` without an `id` filter no longer mentions a version or a roadmap.

## 1.0.0 — 2026-10-23

First public release. See the README for the full API overview.

### Requirements

- PHP 8.5.12 or later.
