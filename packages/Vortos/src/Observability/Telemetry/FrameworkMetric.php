<?php

declare(strict_types=1);

namespace Vortos\Observability\Telemetry;

enum FrameworkMetric: string
{
    case HttpRequestsTotal = 'http_requests_total';
    case HttpRequestDurationMs = 'http_request_duration_ms';
    case HttpBlockedTotal = 'http_blocked_total';
    case HttpClientAddressTotal = 'http_client_address_total';
    case CqrsCommandsTotal = 'cqrs_commands_total';
    case CqrsCommandFailuresTotal = 'cqrs_command_failures_total';
    case CqrsCommandDurationMs = 'cqrs_command_duration_ms';
    case CqrsQueriesTotal = 'cqrs_queries_total';
    case CqrsQueryFailuresTotal = 'cqrs_query_failures_total';
    case CqrsQueryDurationMs = 'cqrs_query_duration_ms';
    case MessagingEventsDispatchedTotal = 'messaging_events_dispatched_total';
    case MessagingEventFailuresTotal = 'messaging_event_failures_total';
    case MessagingEventDurationMs = 'messaging_event_duration_ms';
    case MessagingMessagesConsumedTotal = 'messaging_messages_consumed_total';
    case MessagingMessageRetriesTotal = 'messaging_message_retries_total';
    case MessagingMessageDurationMs = 'messaging_message_duration_ms';
    case MessagingMessageMemoryGrowthBytes = 'messaging_message_memory_growth_bytes';
    case MessagingConsumerLag = 'messaging_consumer_lag';
    case MessagingConsumerPollCyclesTotal = 'messaging_consumer_poll_cycles_total';
    case MessagingConsumerAssignedPartitions = 'messaging_consumer_assigned_partitions';
    case BackupPresent = 'backup_present';
    case BackupLastSuccessAgeSeconds = 'backup_last_success_age_seconds';
    case BackupLastSuccessSizeBytes = 'backup_last_success_size_bytes';
    case BackupDrillLastOutcome = 'backup_drill_last_outcome';
    case BackupDrillLastRtoMs = 'backup_drill_last_rto_ms';
    case BackupDrillLastAgeSeconds = 'backup_drill_last_age_seconds';
    case BackupDrillWalSegmentsReplayed = 'backup_drill_wal_segments_replayed';
    case BackupDrillRestorePointAgeSeconds = 'backup_drill_restore_point_age_seconds';
    case BackupRpoExposureSeconds = 'backup_rpo_exposure_seconds';
    case BackupRpoObjectiveSeconds = 'backup_rpo_objective_seconds';
    case BackupRtoProjectedSeconds = 'backup_rto_projected_seconds';
    case BackupRtoProjectedAtNextAnchorSeconds = 'backup_rto_projected_at_next_anchor_seconds';
    case BackupRtoObjectiveSeconds = 'backup_rto_objective_seconds';
    case SupervisorProgramUp = 'supervisor_program_up';
    case SupervisorProgramUptimeSeconds = 'supervisor_program_uptime_seconds';
    case SupervisorProgramRestartsTotal = 'supervisor_program_restarts_total';
    case SupervisorProgramMemoryBytes = 'supervisor_program_memory_bytes';
    case OutboxBacklogSize = 'outbox_backlog_size';
    case OutboxOldestPendingAgeSeconds = 'outbox_oldest_pending_age_seconds';
    case DlqBacklogSize = 'dlq_backlog_size';
    case DlqOldestFailedAgeSeconds = 'dlq_oldest_failed_age_seconds';
    case CacheOperationsTotal = 'cache_operations_total';
    case DbQueriesTotal = 'db_queries_total';
    case DbQueryDurationMs = 'db_query_duration_ms';
    case TenancyUnscopedAccessTotal = 'tenancy_unscoped_access_total';
    case SecurityEventsTotal = 'security_events_total';
    case RateLimitAllowedTotal = 'rate_limit_allowed_total';
    case RateLimitBlockedTotal = 'rate_limit_blocked_total';
    case RateLimitStoreUnavailableTotal = 'rate_limit_store_unavailable_total';
    case QuotaAllowedTotal = 'quota_allowed_total';
    case QuotaBlockedTotal = 'quota_blocked_total';
    case QuotaConsumedTotal = 'quota_consumed_total';
    case FeatureAccessAllowedTotal = 'feature_access_allowed_total';
    case FeatureAccessDeniedTotal = 'feature_access_denied_total';
    case FeatureFlagEvaluationsTotal = 'feature_flag_evaluations_total';
}
