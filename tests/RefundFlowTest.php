<?php

// SPDX-License-Identifier: GPL-2.0-or-later
// Copyright (c) 2026 Paymos

declare(strict_types=1);

namespace PaymosHikaShop\Tests;

use DateTimeImmutable;
use Joomla\Database\Mysqli\MysqliDriver;
use Paymos\Client;
use Paymos\ClientConfig;
use Paymos\Http\HttpResponse;
use Paymos\Http\TransportInterface;
use Paymos\Plugin\AesGcmEnvelope;
use Paymos\Plugin\NativeRefundProjectorInterface;
use Paymos\Plugin\RefundCoordinator;
use Paymos\Plugin\RefundIntent;
use Paymos\Plugin\RefundStates;
use Paymos\Webhook\WebhookEvent;
use PaymosHikaShop\ConnectAdmin;
use PaymosHikaShop\Payments;
use PaymosHikaShop\RefundAdapter;
use PaymosHikaShop\RefundStore;
use PaymosHikaShop\Store;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

defined('_JEXEC') || define('_JEXEC', 1);

final class RefundFlowTest extends TestCase
{
    private const TOKEN = 'refund-token-fixture-0001';
    private const OTHER_TOKEN = 'refund-token-fixture-0002';

    public function testFullRefundNeedsVerifiedCompletionAndProjectsExactlyOnce(): void
    {
        [$adapter, $fixture] = $this->scenario();
        self::assertTrue($adapter->panel(17, 42)['allow_full']);
        self::assertSame([], $fixture->requests);

        $pending = $this->submit($adapter, 'full');
        self::assertSame('pending', $pending['status']);
        self::assertSame('confirmed', $fixture->orders[42]['order_status']);
        self::assertSame(0, $fixture->nativeWrites);
        self::assertCount(1, $fixture->histories);
        self::assertSame('wd_fixture', $fixture->payload()['withdrawal_id']);
        self::assertSame('sandbox', $fixture->payload()['environment']);
        self::assertSame('1234', $fixture->payload()['full_draft']['amount_minor']);
        self::assertSame(['pk_test_fixture'], array_values(array_unique(array_column($fixture->requests, 'key'))));

        $fixture->refundStatus = 'completed';
        $event = $fixture->event();
        $adapter->callback($event, 'sandbox');
        $adapter->callback($event, 'sandbox');
        $completed = $this->submit($adapter, 'full');
        self::assertSame(['status' => 'completed', 'operation_id' => $pending['operation_id']], $completed);
        self::assertSame('refunded', $fixture->orders[42]['order_status']);
        self::assertSame(1, $fixture->nativeWrites);
        self::assertSame(4, $fixture->stock);
        self::assertCount(1, $fixture->posts);
        self::assertCount(1, $fixture->projections);
        self::assertCount(2, $fixture->histories);
        self::assertSame('12.34 EUR', $fixture->histories[2]['history_amount']);
        self::assertSame(0, $fixture->histories[2]['history_notified']);
        self::assertSame('applied', $fixture->payload()['projection_state']);
        $this->reject('refund_payment_unresolved_or_refunded', fn () => $this->submit($adapter, 'full', self::OTHER_TOKEN));
    }

    public function testOverpaymentOnlyWritesCryptoHistoryAndManualReconcileRecoversMissedCallback(): void
    {
        [$adapter, $fixture] = $this->scenario('paid_over');
        $fixture->orders[42]['order_status'] = 'shipped';
        $fixture->mode = 'sandbox';
        self::assertTrue($adapter->panel(17, 42)['allow_overpayment']);
        $pending = $this->submit($adapter, 'overpayment');
        self::assertSame('pending', $pending['status']);
        self::assertNull($fixture->payload()['full_draft']);

        $fixture->mode = 'live';
        $fixture->setRefundsEnabled(false);
        $fixture->refundStatus = 'completed';
        $checked = $adapter->adminAction('reconcile', 17, 42, ['operation_id' => $pending['operation_id']]);
        self::assertSame('completed', $checked['status']);
        self::assertSame('shipped', $fixture->orders[42]['order_status']);
        self::assertSame(3, $fixture->stock);
        self::assertSame(0, $fixture->nativeWrites);
        self::assertSame('1.1 USDT/TRON', $fixture->histories[2]['history_amount']);
        self::assertSame('shipped', $fixture->histories[2]['history_new_status']);
        self::assertSame('USDT/TRON', $fixture->payload()['projection']['cryptoAsset']);
        self::assertSame(['pk_test_fixture'], array_values(array_unique(array_column($fixture->requests, 'key'))));
        self::assertCount(1, $fixture->posts);
    }

    #[TestWith(['paid', 'paid_over'])]
    #[TestWith(['paid_over', 'paid'])]
    public function testOverpaymentRequiresBothTheLocalAttemptAndTheApiToBePaidOver(string $localStatus, string $apiStatus): void
    {
        [$adapter, $fixture] = $this->scenario($localStatus);
        $fixture->invoiceStatus = $apiStatus;

        $this->reject('refund_server_action_unavailable', fn () => $this->submit($adapter, 'overpayment'));
        self::assertSame(['GET'], array_column($fixture->requests, 'method'));
        self::assertSame([], $fixture->posts);
        self::assertSame([], $fixture->intents);
        self::assertSame('confirmed', $fixture->orders[42]['order_status']);
    }

    public function testRefundPostDecidesEligibilityWithoutChangingTheNativeOrderOnDenial(): void
    {
        [$adapter, $fixture] = $this->scenario();
        $fixture->invoiceStatus = 'paid_over';
        $fixture->refundWindowExpired = true;

        $failed = $this->submit($adapter, 'full');
        self::assertSame('failed', $failed['status']);
        self::assertSame('failed', $fixture->payload()['cash_state']);
        self::assertSame('none', $fixture->payload()['projection_state']);
        self::assertSame('refund_window_expired', $fixture->payload()['review_reason']);
        self::assertNull($fixture->payload()['withdrawal_id']);

        self::assertSame($failed, $adapter->adminAction('reconcile', 17, 42, ['operation_id' => $failed['operation_id']]));
        self::assertSame($failed, $this->submit($adapter, 'full'));
        self::assertSame(['GET', 'GET', 'POST'], array_column($fixture->requests, 'method'));
        self::assertSame(['pk_test_fixture'], array_values(array_unique(array_column($fixture->requests, 'key'))));
        self::assertCount(1, $fixture->posts);
        self::assertSame([], $fixture->withdrawals);
        self::assertSame([], $fixture->projections);
        self::assertSame(0, $fixture->nativeWrites);
        self::assertSame('confirmed', $fixture->orders[42]['order_status']);
        self::assertSame(3, $fixture->stock);
        self::assertCount(1, $fixture->histories);
    }

    public function testDeliveredOrderCanRefundOnlyWithAnExactPaidEffect(): void
    {
        [$adapter, $fixture] = $this->scenario();
        $fixture->orders[42]['order_status'] = 'delivered';
        $paidHistory = $fixture->histories;
        $fixture->histories = [];
        self::assertFalse($adapter->panel(17, 42)['allow_full']);
        $this->reject('refund_payment_projection_unverified', fn () => $this->submit($adapter, 'full'));
        self::assertSame([], $fixture->requests);

        $fixture->histories = $paidHistory;
        self::assertTrue($adapter->panel(17, 42)['allow_full']);
        $this->submit($adapter, 'full');
        $fixture->refundStatus = 'completed';
        $adapter->callback($fixture->event(), 'sandbox');
        self::assertSame('refunded', $fixture->orders[42]['order_status']);
        self::assertCount(1, $fixture->posts);
    }

    public function testAnExternalRefundMarksThePaidOrderForReview(): void
    {
        [$adapter, $fixture] = $this->scenario();
        $adapter->callback($fixture->event([
            'withdrawal_id' => 'wd_external', 'external_order_id' => 'an-outside-refund',
        ]), 'sandbox');

        $panel = $adapter->panel(17, 42);
        self::assertSame('review', $panel['status']);
        self::assertFalse($panel['allow_full']);
        self::assertSame('confirmed', $fixture->orders[42]['order_status']);
        self::assertSame([], $fixture->requests);
        self::assertSame([], $fixture->intents);
    }

    public function testLostPostReplaysOnlyTheOriginalWithdrawalAndRejectsASecondToken(): void
    {
        [$adapter, $fixture] = $this->scenario();
        $fixture->loseNextPost = true;

        $pending = $this->submit($adapter, 'full');
        self::assertSame('pending', $pending['status']);
        self::assertSame('unknown', $fixture->payload()['cash_state']);
        self::assertNull($fixture->payload()['withdrawal_id']);
        self::assertCount(1, $fixture->withdrawals);
        $this->reject('refund_payment_unresolved_or_refunded', fn () => $this->submit($adapter, 'full', self::OTHER_TOKEN));

        $fixture->refundStatus = 'completed';
        $checked = $adapter->adminAction('reconcile', 17, 42, ['operation_id' => $pending['operation_id']]);
        self::assertSame('completed', $checked['status']);
        self::assertCount(2, $fixture->posts);
        self::assertSame($fixture->posts[0], $fixture->posts[1]);
        self::assertCount(1, $fixture->withdrawals);
        self::assertSame(1, $fixture->nativeWrites);
    }

    public function testAgedUnknownRefundRemainsRecoverableWithTheOriginalKey(): void
    {
        [$adapter, $fixture] = $this->scenario();
        $fixture->loseNextPost = true;
        $started = $this->submit($adapter, 'full');
        $fixture->now = $fixture->now->modify('+2 days');
        $fixture->loseNextPost = true;

        $review = $adapter->adminAction('reconcile', 17, 42, ['operation_id' => $started['operation_id']]);
        self::assertSame('review', $review['status']);
        self::assertSame('refund_unresolved_24h', $fixture->payload()['review_reason']);
        self::assertSame('unknown', $fixture->payload()['cash_state']);
        self::assertSame(0, $fixture->nativeWrites);

        $fixture->refundStatus = 'completed';
        $adapter->callback($fixture->event(), 'sandbox');
        self::assertSame('refunded', $fixture->orders[42]['order_status']);
        self::assertSame(1, $fixture->nativeWrites);
        self::assertCount(3, $fixture->posts);
        self::assertCount(1, $fixture->withdrawals);
        self::assertNull($fixture->payload()['review_reason']);
    }

    #[TestWith([401])]
    #[TestWith([403])]
    #[TestWith([404])]
    public function testAcceptedRefundWithATemporaryReadDenialIsReadAgainAndProjected(int $status): void
    {
        [$adapter, $fixture] = $this->scenario();
        // Paymos accepted the POST; only the read right after it is denied, once.
        $fixture->refundGetDenials = [$status];

        $started = $this->submit($adapter, 'full');
        self::assertSame('review', $started['status']);
        self::assertSame('refund_read_unavailable', $fixture->payload()['review_reason']);
        self::assertSame('confirmed', $fixture->orders[42]['order_status']);
        self::assertSame(0, $fixture->nativeWrites);

        $fixture->refundStatus = 'completed';
        $checked = $adapter->adminAction('reconcile', 17, 42, ['operation_id' => $started['operation_id']]);
        self::assertSame(['status' => 'completed', 'operation_id' => $started['operation_id']], $checked);
        self::assertSame('wd_fixture', $fixture->payload()['withdrawal_id']);
        self::assertNull($fixture->payload()['review_reason']);
        self::assertSame('refunded', $fixture->orders[42]['order_status']);
        self::assertSame(1, $fixture->nativeWrites);
        self::assertCount(1, $fixture->posts);
    }

    public function testUnknownPostCannotAdoptAWithdrawalIdFromTheEvent(): void
    {
        [$adapter, $fixture] = $this->scenario();
        $fixture->loseNextPost = true;
        $this->submit($adapter, 'full');
        $fixture->refundStatus = 'completed';
        $wrongId = $fixture->event(['withdrawal_id' => 'wd_wrong']);

        $this->reject('refund_callback_scope_conflict', fn () => $adapter->callback($wrongId, 'sandbox'));
        self::assertSame('wd_fixture', $fixture->payload()['withdrawal_id']);
        self::assertSame('completed', $fixture->payload()['cash_state']);
        self::assertSame('confirmed', $fixture->orders[42]['order_status']);
        self::assertSame(0, $fixture->nativeWrites);

        $adapter->callback($fixture->event(), 'sandbox');
        self::assertSame('refunded', $fixture->orders[42]['order_status']);
        self::assertSame(1, $fixture->nativeWrites);
        self::assertCount(1, $fixture->withdrawals);
    }

    public function testCallbackReadTimeoutCannotAcknowledgeAnOldPendingSnapshot(): void
    {
        [$adapter, $fixture] = $this->scenario();
        $this->submit($adapter, 'full');
        $fixture->refundStatus = 'completed';
        $fixture->loseNextGet = true;

        $event = $fixture->event();
        $this->reject('refund_callback_unverified', fn () => $adapter->callback($event, 'sandbox'));
        self::assertSame('created', $fixture->payload()['observation']['status']);
        self::assertSame(0, $fixture->nativeWrites);

        $adapter->callback($event, 'sandbox');
        self::assertSame(1, $fixture->nativeWrites);
    }

    public function testOrderTokenProjectAndDestinationAreCheckedBeforeRefundPost(): void
    {
        [$adapter, $fixture] = $this->scenario();
        $this->reject('refund_mode_and_token_only', fn () => $adapter->adminAction('refund', 17, 42,
            ['mode' => 'full', 'request_token' => self::TOKEN, 'destination_address' => 'untrusted-wallet']));
        $this->reject('refund_mapping_conflict', fn () => $adapter->adminAction('refund', 18, 42,
            ['mode' => 'full', 'request_token' => self::TOKEN]));
        self::assertSame([], $fixture->requests);

        $fixture->invoiceProject = 'prj_other';
        $this->reject('refund_invoice_snapshot_conflict', fn () => $this->submit($adapter, 'full'));
        self::assertSame([], $fixture->intents);
        self::assertSame([], $fixture->posts);

        $fixture->invoiceProject = 'prj_fixture';
        $pending = $this->submit($adapter, 'full');
        $this->reject('refund_mapping_conflict', fn () => $adapter->adminAction('reconcile', 17, 43,
            ['operation_id' => $pending['operation_id']]));
        $this->reject('refund_mapping_conflict', fn () => $adapter->adminAction('refund', 17, 43,
            ['mode' => 'full', 'request_token' => self::TOKEN]));
        $before = count($fixture->requests);
        $this->reject('refund_callback_scope_conflict', fn () => $adapter->callback(
            $fixture->event(['project_id' => 'prj_other']), 'sandbox'));
        $this->reject('refund_callback_scope_conflict', fn () => $adapter->callback(
            $fixture->event(['is_test' => false]), 'live'));
        self::assertCount($before, $fixture->requests);
        self::assertCount(1, $fixture->posts);
        self::assertSame(0, $fixture->nativeWrites);
    }

    public function testProjectionFailureRollsBackNativeStatusStockAndHistoryBeforeRecovery(): void
    {
        [$adapter, $fixture] = $this->scenario();
        $pending = $this->submit($adapter, 'full');
        $fixture->refundStatus = 'completed';
        $fixture->failNativeWrite = true;
        $adapter->callback($fixture->event(), 'sandbox');

        self::assertSame('confirmed', $fixture->orders[42]['order_status']);
        self::assertSame(3, $fixture->stock);
        self::assertSame(0, $fixture->nativeWrites);
        self::assertCount(1, $fixture->histories);
        self::assertSame([], $fixture->projections);
        self::assertSame('completed', $fixture->payload()['observation']['status']);
        self::assertSame('native_projection_unknown', $fixture->payload()['review_reason']);

        $checked = $adapter->adminAction('reconcile', 17, 42, ['operation_id' => $pending['operation_id']]);
        self::assertSame('completed', $checked['status']);
        self::assertSame(1, $fixture->nativeWrites);
        self::assertSame(4, $fixture->stock);
        self::assertCount(2, $fixture->histories);
        self::assertCount(1, $fixture->posts);
    }

    public function testOrphanNativeMarkerTriggersReviewAndNeverProjectsAgain(): void
    {
        [$adapter, $fixture] = $this->scenario();
        $pending = $this->submit($adapter, 'full');
        $marker = 'paymos:refund:' . $pending['operation_id'] . ':full';
        $fixture->histories[2] = array_replace($fixture->histories[1], ['history_id' => 2, 'history_data' => $marker]);
        $fixture->refundStatus = 'completed';

        $adapter->callback($fixture->event(), 'sandbox');
        self::assertSame('review', $adapter->panel(17, 42)['status']);
        self::assertSame('refund_partial_native_write', $fixture->payload()['review_reason']);
        self::assertSame('confirmed', $fixture->orders[42]['order_status']);
        self::assertSame(0, $fixture->nativeWrites);
        self::assertCount(2, $fixture->histories);
        self::assertCount(1, $fixture->posts);
    }

    public function testComposerManifestRequiresPaymosPhpSdkOneTen(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('^1.12.0', $composer['require']['paymos/php-sdk'] ?? null);
        self::assertSame('refund_preflight_retry', NativeRefundProjectorInterface::PREFLIGHT_RETRY);
    }

    public function testDisabledRefundsSnapshotAllowsPanelPreflightAndSubmitWhenContractValid(): void
    {
        [$adapter, $fixture] = $this->scenario('paid_over');
        $fixture->setCredentials(false, 1);

        $panel = $adapter->panel(17, 42);
        self::assertTrue($panel['allow_full']);
        self::assertTrue($panel['allow_overpayment']);

        $pending = $this->submit($adapter, 'overpayment');
        self::assertSame('pending', $pending['status']);
        self::assertCount(1, $fixture->posts);

        [$adapterMissingContract, $fixtureMissingContract] = $this->scenario();
        $fixtureMissingContract->setCredentials(true, null);
        self::assertFalse($adapterMissingContract->panel(17, 42)['allow_full']);
        $this->reject('refund_reconnect_required', fn () => $this->submit($adapterMissingContract, 'full'));
        self::assertSame([], $fixtureMissingContract->requests);
    }

    public function testPreflightReturnsRetryOnTransientInvoiceErrorsAndMapsPreCreateToUnavailable(): void
    {
        [$adapter, $fixture] = $this->scenario();
        $fixture->invoiceResponse = new HttpResponse(429, '{"code":"rate_limited"}', ['Content-Type' => 'application/problem+json']);
        $this->reject('refund_preflight_unavailable', fn () => $this->submit($adapter, 'full', self::TOKEN));
        self::assertSame([], $fixture->intents);

        $fixture->invoiceResponse = new HttpResponse(502, '{"code":"bad_gateway"}', ['Content-Type' => 'application/problem+json']);
        $this->reject('refund_preflight_unavailable', fn () => $this->submit($adapter, 'full', self::TOKEN));
        self::assertSame([], $fixture->intents);

        $fixture->invoiceResponse = null;
        $fixture->loseNextInvoiceGet = true;
        $this->reject('refund_preflight_unavailable', fn () => $this->submit($adapter, 'full', self::TOKEN));
        self::assertSame([], $fixture->intents);

        $fixture->invoiceResponse = new HttpResponse(404, json_encode([
            'type' => 'https://paymos.io/docs/errors/codes#invoice_not_found',
            'title' => 'Not Found',
            'status' => 404,
            'detail' => 'Invoice not found.',
            'code' => 'invoice_not_found',
        ], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/problem+json']);
        $this->reject('invoice_not_found', fn () => $this->submit($adapter, 'full', self::TOKEN));
        self::assertSame([], $fixture->intents);

        [$coordAdapter, $coordFixture, $refunds, $connect, $clientFactory, $store] = $this->scenarioWithInternals('paid_over');
        $operationId = RefundStore::operationId();
        $coordFixture->now = new DateTimeImmutable('2026-11-07T14:00:00.000000+00:00');
        $intent = new RefundIntent([
            'operation_id' => $operationId,
            'installation_id' => $store->installationId(),
            'request_token' => self::TOKEN,
            'platform' => 'hikashop',
            'native_payment_key' => 'hikashop:42',
            'method_id' => 17,
            'native_snapshot' => ['amount_decimal' => '12.34', 'currency' => 'EUR', 'order_status' => 'confirmed'],
            'invoice_id' => 'inv_fixture',
            'project_id' => 'prj_fixture',
            'environment' => 'sandbox',
            'mode' => RefundStates::OVERPAYMENT,
            'full_draft' => null,
        ]);

        $refunds->withPaymentLock('hikashop:42', function () use ($coordAdapter, $coordFixture, $refunds, $connect, $clientFactory, $intent): void {
            $saved = $refunds->createIntent($intent);
            $coordFixture->invoiceResponse = new HttpResponse(404, json_encode([
                'type' => 'https://paymos.io/docs/errors/codes#invoice_not_found',
                'title' => 'Not Found',
                'status' => 404,
                'detail' => 'Invoice not found.',
                'code' => 'invoice_not_found',
            ], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/problem+json']);
            self::assertSame('invoice_not_found', $coordAdapter->preflight($saved));

            $coordFixture->invoiceResponse = new HttpResponse(429, '{"code":"rate_limited"}', []);
            self::assertSame(NativeRefundProjectorInterface::PREFLIGHT_RETRY, $coordAdapter->preflight($saved));

            $coordFixture->invoiceResponse = new HttpResponse(503, '{"code":"unavailable"}', []);
            self::assertSame(NativeRefundProjectorInterface::PREFLIGHT_RETRY, $coordAdapter->preflight($saved));

            $coordFixture->invoiceResponse = null;
            $coordFixture->loseNextInvoiceGet = true;
            self::assertSame(NativeRefundProjectorInterface::PREFLIGHT_RETRY, $coordAdapter->preflight($saved));

            $coordFixture->invoiceResponse = new HttpResponse(429, '{"code":"rate_limited"}', []);
            $keys = $connect->credentials(17)['sandbox'];
            $coordinator = new RefundCoordinator($clientFactory($keys), $refunds, $coordAdapter, static fn (): DateTimeImmutable => $coordFixture->now);
            $coordinator->submit($saved->operationId());

            $retryPending = $refunds->getIntent($saved->operationId());
            self::assertSame(RefundStates::NOT_SUBMITTED, $retryPending->cashState());
            self::assertSame(NativeRefundProjectorInterface::PREFLIGHT_RETRY, $retryPending->toArray()['review_reason']);
            self::assertSame([], $coordFixture->posts);

            $coordFixture->invoiceResponse = null;
            $coordinator->submit($saved->operationId());
            $submitted = $refunds->getIntent($saved->operationId());
            self::assertSame(RefundStates::CREATED, $submitted->cashState());
            self::assertCount(1, $coordFixture->posts);
        });
    }

    public function testMissingRefundSummaryAllowsRefundsAndSuppressesCompletedOverpayment(): void
    {
        [$adapter, $fixture] = $this->scenario('paid_over');
        $panel = $adapter->panel(17, 42);
        self::assertTrue($panel['allow_overpayment']);
        self::assertTrue($panel['allow_full']);

        $pending = $this->submit($adapter, 'overpayment');
        $fixture->refundStatus = 'completed';
        $completed = $adapter->adminAction('reconcile', 17, 42, ['operation_id' => $pending['operation_id']]);
        self::assertSame('completed', $completed['status']);

        $afterPanel = $adapter->panel(17, 42);
        self::assertFalse($afterPanel['allow_overpayment']);
        self::assertTrue($afterPanel['allow_full']);

        $this->reject('refund_server_action_unavailable', fn () => $this->submit($adapter, 'overpayment', self::OTHER_TOKEN));
        self::assertCount(1, $fixture->posts);

        $fixture->refundSummary = ['can_refund_full' => false, 'can_refund_overpayment' => false];
        $this->reject('refund_server_action_unavailable', fn () => $this->submit($adapter, 'full', self::OTHER_TOKEN));
        self::assertCount(1, $fixture->posts);

        $fixture->refundSummary = null;
        $fixture->refundStatus = 'created';
        $fullPending = $this->submit($adapter, 'full', self::OTHER_TOKEN);
        self::assertSame('pending', $fullPending['status']);
        self::assertCount(2, $fixture->posts);
    }

    public function testCallbackDuringRecoverableReadUnavailableThrowsUnverifiedAndRetriesToCompletion(): void
    {
        [$adapter, $fixture] = $this->scenario();
        $fixture->refundGetDenials = [404, 404];

        $started = $this->submit($adapter, 'full');
        self::assertSame('review', $started['status']);
        self::assertSame('refund_read_unavailable', $fixture->payload()['review_reason']);
        self::assertSame('wd_fixture', $fixture->payload()['candidate_withdrawal_id']);
        self::assertSame(1, $fixture->payload()['read_retry_count']);

        $fixture->refundStatus = 'completed';
        $event = $fixture->event();
        $this->reject('refund_callback_unverified', fn () => $adapter->callback($event, 'sandbox'));
        self::assertSame(2, $fixture->payload()['read_retry_count']);
        self::assertSame('confirmed', $fixture->orders[42]['order_status']);
        self::assertSame(0, $fixture->nativeWrites);

        $adapter->callback($event, 'sandbox');
        self::assertSame('refunded', $fixture->orders[42]['order_status']);
        self::assertSame('wd_fixture', $fixture->payload()['withdrawal_id']);
        self::assertNull($fixture->payload()['review_reason']);
        self::assertSame(1, $fixture->nativeWrites);
        self::assertCount(1, $fixture->posts);
    }

    public function testCallbackStopsThrowingUnverifiedOnceMaxReadRetriesAreExhausted(): void
    {
        [$adapter, $fixture] = $this->scenario();
        $fixture->refundGetDenials = array_fill(0, RefundCoordinator::MAX_READ_RETRIES, 404);

        $this->submit($adapter, 'full');
        self::assertSame(1, $fixture->payload()['read_retry_count']);

        $event = $fixture->event();
        for ($retry = 2; $retry < RefundCoordinator::MAX_READ_RETRIES; $retry++) {
            $this->reject('refund_callback_unverified', fn () => $adapter->callback($event, 'sandbox'));
            self::assertSame($retry, $fixture->payload()['read_retry_count']);
        }

        // The 6th failed read hits MAX_READ_RETRIES: permanent review is accepted without infinite 503 retries.
        $adapter->callback($event, 'sandbox');
        self::assertSame(RefundCoordinator::MAX_READ_RETRIES, $fixture->payload()['read_retry_count']);
        self::assertSame('review', $fixture->payload()['cash_state']);
        self::assertSame('refund_read_unavailable', $fixture->payload()['review_reason']);
        self::assertSame('confirmed', $fixture->orders[42]['order_status']);
        self::assertSame(0, $fixture->nativeWrites);
    }

    #[TestWith(['full', 'shipped'])]
    #[TestWith(['full', 'delivered'])]
    #[TestWith(['overpayment', 'shipped'])]
    #[TestWith(['overpayment', 'delivered'])]
    public function testOrderFulfillmentDuringInFlightRefundProjectsCleanlyWithoutNativeReview(string $mode, string $advancedStatus): void
    {
        [$adapter, $fixture] = $this->scenario($mode === 'overpayment' ? 'paid_over' : 'paid');
        $pending = $this->submit($adapter, $mode);
        self::assertSame('pending', $pending['status']);
        self::assertArrayNotHasKey('order_status', $fixture->payload()['native_snapshot']);
        self::assertSame('inv_fixture', $fixture->payload()['native_snapshot']['invoice_id']);
        self::assertSame(17, $fixture->payload()['native_snapshot']['method_id']);

        // Store fulfills the order while the Paymos refund is in flight.
        $fixture->orders[42]['order_status'] = $advancedStatus;
        $fixture->refundStatus = 'completed';
        $adapter->callback($fixture->event(), 'sandbox');

        self::assertSame('completed', $fixture->payload()['cash_state']);
        self::assertSame('applied', $fixture->payload()['projection_state']);
        self::assertNull($fixture->payload()['review_reason']);
        self::assertSame($mode === 'full' ? 'refunded' : $advancedStatus, $fixture->orders[42]['order_status']);

        $checked = $adapter->adminAction('reconcile', 17, 42, ['operation_id' => $pending['operation_id']]);
        self::assertSame('completed', $checked['status']);
        self::assertSame('applied', $fixture->payload()['projection_state']);
    }

    public function testDelayedOverpaymentCallbackAndReconcileAfterFullRefundDoNotCorruptIntoNativeReview(): void
    {
        [$adapter, $fixture] = $this->scenario('paid_over');
        $overpayment = $this->submit($adapter, 'overpayment', self::TOKEN);
        $fixture->refundStatus = 'completed';
        $overpaymentEvent = $fixture->event();
        $adapter->callback($overpaymentEvent, 'sandbox');
        self::assertSame('confirmed', $fixture->orders[42]['order_status']);

        $fixture->refundStatus = 'created';
        $full = $this->submit($adapter, 'full', self::OTHER_TOKEN);
        $fixture->refundStatus = 'completed';
        $fullEvent = $fixture->event([
            'withdrawal_id' => 'wd_fixture_2',
            'external_order_id' => $fixture->posts[1]['external_order_id'],
        ]);
        $adapter->callback($fullEvent, 'sandbox');
        self::assertSame('refunded', $fixture->orders[42]['order_status']);
        self::assertSame(1, $fixture->nativeWrites);

        // Delayed overpayment webhook and manual reconcile after full refund must both keep overpayment APPLIED.
        $adapter->callback($overpaymentEvent, 'sandbox');
        $reconciled = $adapter->adminAction('reconcile', 17, 42, ['operation_id' => $overpayment['operation_id']]);
        self::assertSame(['status' => 'completed', 'operation_id' => $overpayment['operation_id']], $reconciled);
        $storedOverpayment = json_decode($fixture->intents[$overpayment['operation_id']]['payload'], true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('completed', $storedOverpayment['cash_state']);
        self::assertSame('applied', $storedOverpayment['projection_state']);
        self::assertNull($storedOverpayment['review_reason']);
        self::assertSame('refunded', $fixture->orders[42]['order_status']);
        self::assertSame(1, $fixture->nativeWrites);
    }

    public function testNativeCurrencyScaleHandlesNullJsonFallbackDuplicatesAndJpy(): void
    {
        [$adapter, $fixture, $refunds] = $this->scenarioWithInternals();
        $fixture->currencies = [
            1 => ['currency_id' => 1, 'currency_code' => 'EUR', 'currency_published' => 1, 'currency_locale' => null],
            2 => ['currency_id' => 2, 'currency_code' => 'USD', 'currency_published' => 1, 'currency_locale' => ''],
            3 => ['currency_id' => 3, 'currency_code' => 'JPY', 'currency_published' => 1, 'currency_locale' => '{"int_frac_digits":0}'],
            4 => ['currency_id' => 4, 'currency_code' => 'KWD', 'currency_published' => 1, 'currency_locale' => '{"frac_digits":3}'],
            5 => ['currency_id' => 5, 'currency_code' => 'CHF', 'currency_published' => 1, 'currency_locale' => serialize(['int_frac_digits' => '', 'frac_digits' => '0'])],
            6 => ['currency_id' => 6, 'currency_code' => 'GBP', 'currency_published' => 1, 'currency_locale' => serialize(['currency_symbol' => '£'])],
            // Duplicate currency_code rows: unpublished id 7 (scale 4), published id 8 (scale 2), specific id 9 (scale 3).
            7 => ['currency_id' => 7, 'currency_code' => 'DUP', 'currency_published' => 0, 'currency_locale' => '{"int_frac_digits":4}'],
            8 => ['currency_id' => 8, 'currency_code' => 'DUP', 'currency_published' => 1, 'currency_locale' => '{"int_frac_digits":2}'],
            9 => ['currency_id' => 9, 'currency_code' => 'DUP', 'currency_published' => 0, 'currency_locale' => '{"int_frac_digits":3}'],
            10 => ['currency_id' => 10, 'currency_code' => 'BAD', 'currency_published' => 1, 'currency_locale' => '{"int_frac_digits":-1}'],
            11 => ['currency_id' => 11, 'currency_code' => 'COR', 'currency_published' => 1, 'currency_locale' => 'not-json-or-serialized'],
        ];

        self::assertSame(2, $refunds->nativeCurrencyScale('EUR', 1));
        self::assertSame(2, $refunds->nativeCurrencyScale('USD', 2));
        self::assertSame(0, $refunds->nativeCurrencyScale('JPY', 3));
        self::assertSame(3, $refunds->nativeCurrencyScale('KWD', 4));
        self::assertSame(0, $refunds->nativeCurrencyScale('CHF', 5));
        self::assertSame(2, $refunds->nativeCurrencyScale('GBP', 6));
        self::assertSame(3, $refunds->nativeCurrencyScale('DUP', 9));
        self::assertSame(2, $refunds->nativeCurrencyScale('DUP'));
        $this->reject('refund_native_currency_unavailable', fn () => $refunds->nativeCurrencyScale('BAD', 10));
        $this->reject('refund_native_currency_unavailable', fn () => $refunds->nativeCurrencyScale('COR', 11));
        $this->reject('refund_native_currency_unavailable', fn () => $refunds->nativeCurrencyScale('ZZZ'));

        // Verify full refund draft for zero-decimal JPY order.
        $fixture->orders[42]['order_currency_id'] = 3;
        $fixture->orders[42]['order_full_price'] = '1500.00000';
        $fixture->setAttemptAmountAndCurrency('1500.00000', 'JPY');
        $pending = $this->submit($adapter, 'full');
        self::assertSame('pending', $pending['status']);
        self::assertSame('1500', $fixture->payload()['full_draft']['amount_minor']);
        self::assertSame(0, $fixture->payload()['full_draft']['currency_scale']);
        self::assertSame('JPY', $fixture->payload()['full_draft']['currency']);
    }

    public function testReadOnlyPanelSkipsWriteLockAndInnodbCheckWhileMutatingPathsEnforceThem(): void
    {
        [$adapter, $fixture] = $this->scenario();
        $fixture->queries = [];

        $panel = $adapter->panel(17, 42);
        self::assertTrue($panel['allow_full']);
        $panelSql = implode("\n", $fixture->queries);
        self::assertStringNotContainsString('GET_LOCK', $panelSql);
        self::assertStringNotContainsString('RELEASE_LOCK', $panelSql);
        self::assertStringNotContainsString('IS_USED_LOCK', $panelSql);
        self::assertStringNotContainsString('information_schema.TABLES', $panelSql);

        $fixture->queries = [];
        $this->submit($adapter, 'full');
        $submitSql = implode("\n", $fixture->queries);
        self::assertStringContainsString('GET_LOCK(', $submitSql);
        self::assertStringContainsString(', 5)', $submitSql);
        self::assertStringContainsString('RELEASE_LOCK(', $submitSql);
        self::assertStringContainsString('information_schema.TABLES', $submitSql);
    }

    public function testPanelPrefersActiveAndReviewRefundsOverSameSecondFailedRefundAndOrdersBySeq(): void
    {
        [$adapter, $fixture, $refunds, , , $store] = $this->scenarioWithInternals();
        $timestamp = $fixture->now->getTimestamp();
        $failedOpId = 'ffffffff-ffff-4fff-8fff-ffffffffffff';
        $pendingOpId = '00000000-0000-4000-8000-000000000001';

        $makePayload = static fn (string $opId, string $token, string $cashState, string $projState, ?string $reason): string => json_encode([
            'operation_id' => $opId,
            'installation_id' => $store->installationId(),
            'request_token' => $token,
            'platform' => 'hikashop',
            'native_payment_key' => 'hikashop:42',
            'method_id' => 17,
            'native_snapshot' => ['amount_decimal' => '12.34', 'currency' => 'EUR', 'invoice_id' => 'inv_fixture', 'method_id' => 17],
            'invoice_id' => 'inv_fixture',
            'project_id' => 'prj_fixture',
            'environment' => 'sandbox',
            'mode' => RefundStates::OVERPAYMENT,
            'full_draft' => null,
            'external_order_id' => 'pmrf:hikashop:' . $store->installationId() . ':' . $opId,
            'withdrawal_id' => null,
            'cash_state' => $cashState,
            'projection_state' => $projState,
            'review_reason' => $reason,
            'created_at' => $timestamp,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $fixture->intents[$failedOpId] = [
            'seq' => 1, 'operation_id' => $failedOpId, 'installation_id' => $store->installationId(),
            'request_token' => 'failed-token-00000001', 'payment_key' => 'hikashop:42',
            'external_order_id' => 'pmrf:hikashop:' . $store->installationId() . ':' . $failedOpId,
            'withdrawal_id' => null, 'order_id' => 42, 'method_id' => 17, 'invoice_id' => 'inv_fixture',
            'payload' => $makePayload($failedOpId, 'failed-token-00000001', RefundStates::FAILED, RefundStates::PROJECTION_NONE, 'refund_window_expired'),
            'created_at' => $timestamp, 'next_due' => $timestamp, 'poll_count' => 1,
        ];
        $fixture->intents[$pendingOpId] = [
            'seq' => 2, 'operation_id' => $pendingOpId, 'installation_id' => $store->installationId(),
            'request_token' => 'pending-token-0000002', 'payment_key' => 'hikashop:42',
            'external_order_id' => 'pmrf:hikashop:' . $store->installationId() . ':' . $pendingOpId,
            'withdrawal_id' => null, 'order_id' => 42, 'method_id' => 17, 'invoice_id' => 'inv_fixture',
            'payload' => $makePayload($pendingOpId, 'pending-token-0000002', RefundStates::PROCESSING, RefundStates::PROJECTION_PENDING, null),
            'created_at' => $timestamp, 'next_due' => $timestamp, 'poll_count' => 0,
        ];

        $fixture->queries = [];
        $panel = $adapter->panel(17, 42);
        self::assertSame($pendingOpId, $panel['operation_id']);
        self::assertSame('pending', $panel['status']);
        self::assertStringContainsString('ORDER BY created_at DESC, seq DESC, operation_id DESC', implode("\n", $fixture->queries));

        // Even if the failed row somehow had a higher seq, active non-terminal pending still wins over failed.
        $fixture->intents[$failedOpId]['seq'] = 99;
        $panel = $adapter->panel(17, 42);
        self::assertSame($pendingOpId, $panel['operation_id']);
        self::assertSame('pending', $panel['status']);
    }

    public function testCustomConfirmedOrderStatusWorksAcrossRefundPanelSubmitAndInspect(): void
    {
        [$adapter, $fixture] = $this->scenario('paid_over');
        $fixture->configRows[] = ['config_namekey' => 'order_confirmed_status', 'config_value' => 'paid_custom'];
        $fixture->orders[42]['order_status'] = 'paid_custom';

        $panel = $adapter->panel(17, 42);
        self::assertTrue($panel['allow_full']);
        self::assertTrue($panel['allow_overpayment']);

        $over = $this->submit($adapter, 'overpayment', self::TOKEN);
        $fixture->refundStatus = 'completed';
        $adapter->callback($fixture->event(), 'sandbox');
        self::assertSame('paid_custom', $fixture->orders[42]['order_status']);
        self::assertSame('completed', $adapter->adminAction('reconcile', 17, 42, ['operation_id' => $over['operation_id']])['status']);

        $fixture->refundStatus = 'created';
        $this->submit($adapter, 'full', self::OTHER_TOKEN);
        $fixture->refundStatus = 'completed';
        $adapter->callback($fixture->event([
            'withdrawal_id' => 'wd_fixture_2',
            'external_order_id' => $fixture->posts[1]['external_order_id'],
        ]), 'sandbox');
        self::assertSame('refunded', $fixture->orders[42]['order_status']);
    }

    public function testUnboundSandboxWithdrawalNeverPoisonsLiveCurrentAttempt(): void
    {
        // B9-02: Unbound sandbox withdrawal on Gen 1 must NOT write paymos_refund_unbound onto LIVE Gen 2.
        [$adapter, $fixture] = $this->scenario();
        $fixture->mode = 'live';
        $fixture->addSecondGeneration('live', 'inv_fixture_live');

        $adapter->callback($fixture->event([
            'withdrawal_id' => 'wd_external_sbx',
            'external_order_id' => 'outside-sbx-refund',
        ]), 'sandbox');

        self::assertSame('paymos_refund_unbound', $fixture->attempts[1]['review_reason']);
        self::assertNull($fixture->attempts[2]['review_reason'], 'LIVE Gen 2 must stay clean.');

        // Even when active mode is toggled back to sandbox, LIVE Gen 2 must still stay clean
        // because $current['environment'] !== $latest['environment'].
        [$adapterToggled, $fixtureToggled] = $this->scenario();
        $fixtureToggled->mode = 'sandbox';
        $fixtureToggled->addSecondGeneration('live', 'inv_fixture_live');
        $adapterToggled->callback($fixtureToggled->event([
            'withdrawal_id' => 'wd_external_sbx_2',
            'external_order_id' => 'outside-sbx-refund-2',
        ]), 'sandbox');
        self::assertSame('paymos_refund_unbound', $fixtureToggled->attempts[1]['review_reason']);
        self::assertNull($fixtureToggled->attempts[2]['review_reason']);

        // When both Gen 1 and Gen 2 are sandbox but active mode is live, Gen 2 must not be mutated.
        [$adapterModeDiff, $fixtureModeDiff] = $this->scenario();
        $fixtureModeDiff->mode = 'live';
        $fixtureModeDiff->addSecondGeneration('sandbox', 'inv_fixture_sbx_2');
        $adapterModeDiff->callback($fixtureModeDiff->event([
            'withdrawal_id' => 'wd_external_sbx_3',
            'external_order_id' => 'outside-sbx-refund-3',
        ]), 'sandbox');
        self::assertSame('paymos_refund_unbound', $fixtureModeDiff->attempts[1]['review_reason']);
        self::assertNull($fixtureModeDiff->attempts[2]['review_reason']);

        // When Gen 1, Gen 2, and active mode are ALL sandbox, both attempts receive paymos_refund_unbound.
        [$adapterSameEnv, $fixtureSameEnv] = $this->scenario();
        $fixtureSameEnv->mode = 'sandbox';
        $fixtureSameEnv->addSecondGeneration('sandbox', 'inv_fixture_sbx_2');
        $adapterSameEnv->callback($fixtureSameEnv->event([
            'withdrawal_id' => 'wd_external_sbx_4',
            'external_order_id' => 'outside-sbx-refund-4',
        ]), 'sandbox');
        self::assertSame('paymos_refund_unbound', $fixtureSameEnv->attempts[1]['review_reason']);
        self::assertSame('paymos_refund_unbound', $fixtureSameEnv->attempts[2]['review_reason']);
    }

    public function testR10A405NonRefundPayoutAndForeignRefundWebhooksReturn200WithZeroApiCalls(): void
    {
        [$adapter, $fixture, , $connect, $clientFactory, $store] = $this->scenarioWithInternals();
        $payments = new Payments(
            $store,
            $connect,
            static fn (): never => throw new \LogicException('Unexpected order projection'),
            $adapter->callback(...),
            $clientFactory
        );
        $now = time();
        $sign = static fn (string $raw, string $secret = 'whsec_test_fixture'): string =>
            't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $raw, $secret);

        // 1. Non-refund merchant payout withdrawal.* (type != 'refund', no invoice_id) -> HTTP 200 + dedup commit + 0 API calls.
        foreach (['payout', 'withdrawal'] as $idx => $payoutType) {
            $eventId = 'evt_merchant_payout_' . $idx;
            $raw = json_encode([
                'event_id' => $eventId,
                'event_type' => 'withdrawal.completed',
                'version' => 1,
                'occurred_at' => $now,
                'data' => [
                    'withdrawal_id' => 'wdr_payout_' . $idx,
                    'type' => $payoutType,
                    'project_id' => 'prj_fixture',
                    'is_test' => true,
                    'status' => 'completed',
                ],
            ], JSON_THROW_ON_ERROR);
            self::assertSame(401, $payments->webhook($raw, $sign($raw, 'whsec_wrong'), $now));
            self::assertSame(200, $payments->webhook($raw, $sign($raw), $now));
            self::assertSame(1, $fixture->events[$eventId]['committed'] ?? 0);
            self::assertSame(200, $payments->webhook($raw, $sign($raw), $now));
        }

        // 2. Foreign withdrawal.* refund (type = 'refund', unknown invoice_id) -> HTTP 200 + dedup commit + 0 API calls.
        $foreignRaw = json_encode([
            'event_id' => 'evt_foreign_refund_wdr',
            'event_type' => 'withdrawal.completed',
            'version' => 1,
            'occurred_at' => $now,
            'data' => [
                'withdrawal_id' => 'wdr_foreign_99',
                'invoice_id' => 'inv_foreign_other_store_99',
                'type' => 'refund',
                'mode' => 'full',
                'project_id' => 'prj_fixture',
                'is_test' => true,
                'status' => 'completed',
            ],
        ], JSON_THROW_ON_ERROR);
        self::assertSame(401, $payments->webhook($foreignRaw, $sign($foreignRaw, 'whsec_wrong'), $now));
        self::assertSame(200, $payments->webhook($foreignRaw, $sign($foreignRaw), $now));
        self::assertSame(1, $fixture->events['evt_foreign_refund_wdr']['committed'] ?? 0);
        self::assertSame(200, $payments->webhook($foreignRaw, $sign($foreignRaw), $now));

        // Zero outbound API calls, zero native writes, local attempt untouched.
        self::assertSame([], $fixture->requests);
        self::assertSame(0, $fixture->nativeWrites);
        self::assertNull($fixture->attempts[1]['review_reason']);
        self::assertSame('confirmed', $fixture->orders[42]['order_status']);
    }

    private function scenario(string $invoiceStatus = 'paid'): array
    {
        [$adapter, $fixture] = $this->scenarioWithInternals($invoiceStatus);
        return [$adapter, $fixture];
    }

    private function scenarioWithInternals(string $invoiceStatus = 'paid'): array
    {
        $fixture = new RefundFlowFixture($invoiceStatus);
        $db = $this->getMockBuilder(MysqliDriver::class)->disableOriginalConstructor()->onlyMethods([
            'setQuery', 'getMonitor', 'setMonitor', 'getPrefix', 'getConnection', 'quote', 'quoteName',
            'loadResult', 'loadAssoc', 'loadAssocList', 'execute', 'getAffectedRows',
        ])->getMock();
        $db->method('setQuery')->willReturnCallback(static function ($sql) use ($db, $fixture) {
            $fixture->sql = $sql;
            return $db;
        });
        $db->method('getMonitor')->willReturnCallback(static fn () => $fixture->monitor);
        $db->method('setMonitor')->willReturnCallback(static function ($monitor) use ($db, $fixture) {
            $fixture->monitor = $monitor;
            return $db;
        });
        $db->method('getPrefix')->willReturn('fixture_');
        $db->method('getConnection')->willReturn($fixture->connection);
        $db->method('quote')->willReturnCallback(static fn (string $s): string => "'" . str_replace("'", "''", $s) . "'");
        $db->method('quoteName')->willReturnCallback(static fn (string $s): string => chr(96) . $s . chr(96));
        foreach (['loadResult', 'loadAssoc', 'loadAssocList', 'execute'] as $method) {
            $db->method($method)->willReturnCallback($fixture->query(...));
        }
        $db->method('getAffectedRows')->willReturnCallback(static fn () => $fixture->affected);

        $store = new Store($db);
        $connect = new ConnectAdmin($store, RefundFlowFixture::SITE, RefundFlowFixture::SECRET);
        $clock = static fn (): DateTimeImmutable => $fixture->now;
        $refunds = new RefundStore($store, $clock);
        $clientFactory = static fn (array $keys): Client => new Client(new ClientConfig($keys['api_key'], $keys['api_secret']), $fixture);
        $adapter = new RefundAdapter($store, $connect, $fixture->project(...), $clientFactory, $clock);

        return [$adapter, $fixture, $refunds, $connect, $clientFactory, $store];
    }

    private function submit(RefundAdapter $adapter, string $mode, string $token = self::TOKEN): array
    {
        return $adapter->adminAction('refund', 17, 42, ['mode' => $mode, 'request_token' => $token]);
    }

    private function reject(string $message, callable $action): void
    {
        try {
            $action();
        } catch (\RuntimeException | \InvalidArgumentException $failure) {
            self::assertSame($message, $failure->getMessage());
            return;
        }

        self::fail('Expected refund operation to refuse: ' . $message);
    }
}

/** Transactional DB and mock API seam. The production Store, SDK and adapter execute together. */
final class RefundFlowFixture implements TransportInterface
{
    public const SITE = 'https://shop.example/shop';
    public const SECRET = 'refund-fixture-secret';
    private const INSTALLATION = '11111111-2222-4333-8444-555555555555';
    private const INVOICE = 'inv_fixture';
    private const INVOICE_ORDER = 'hikashop_fixture';
    private const RECIPIENT = 'TRON-fixture-originating-sender';

    public readonly object $connection;
    public DateTimeImmutable $now;
    public mixed $monitor = null;
    public string $sql = '';
    public int $affected = 0;
    public array $orders;
    public array $intents = [];
    public array $histories = [];
    public array $projections = [];
    public array $requests = [];
    public array $posts = [];
    public array $withdrawals = [];
    public string $invoiceProject = 'prj_fixture';
    public string $invoiceStatus;
    public string $refundStatus = 'created';
    public string $mode = 'live';
    public int $stock = 3;
    public int $nativeWrites = 0;
    public bool $loseNextPost = false;
    public bool $loseNextGet = false;
    /** @var list<int> HTTP statuses for the next refund detail reads. */
    public array $refundGetDenials = [];
    public bool $loseNextInvoiceGet = false;
    public bool $failNativeWrite = false;
    public bool $refundWindowExpired = false;
    public ?HttpResponse $invoiceResponse = null;
    public ?array $refundSummary = null;

    public array $queries = [];
    public array $events = [];
    public array $configRows = [
        ['config_namekey' => 'cancelled_order_status', 'config_value' => 'cancelled,refunded'],
    ];
    public array $currencies = [
        1 => ['currency_id' => 1, 'currency_code' => 'EUR', 'currency_published' => 1, 'currency_locale' => null],
    ];
    private int $nextSeq = 0;
    private ?array $transaction = null;
    private string $credentials;
    public array $attempts = [];
    private array $attempt;
    private string $paymentMarker;

    public function __construct(string $invoiceStatus)
    {
        $this->invoiceStatus = $invoiceStatus;
        $this->connection = new \stdClass();
        $this->now = new DateTimeImmutable('2026-11-07T14:00:00.000000+00:00');
        $order = ['order_payment_id' => '17', 'order_payment_method' => 'paymos', 'order_status' => 'confirmed',
            'order_full_price' => '12.34000', 'order_currency_id' => 1];
        $this->orders = [42 => ['order_id' => 42] + $order, 43 => ['order_id' => 43] + $order];
        $this->attempt = [
            'order_id' => 42, 'generation' => 1, 'method_id' => 17, 'environment' => 'sandbox', 'project_id' => 'prj_fixture',
            'external_order_id' => self::INVOICE_ORDER, 'invoice_id' => self::INVOICE,
            'status' => $invoiceStatus, 'review_reason' => null, 'amount' => '12.34000', 'currency' => 'EUR',
            'payment_url' => 'https://checkout.paymos.io/invoice/' . self::INVOICE,
        ];
        $this->attempts = [1 => $this->attempt];
        $this->paymentMarker = 'paymos:paid:' . hash('sha256', self::INVOICE);
        $this->history(42, 'confirmed', ['notified' => 0, 'amount' => '', 'data' => $this->paymentMarker, 'type' => 'payment']);
        $this->currencies[1]['currency_locale'] = serialize(['int_frac_digits' => 2]);
        $this->setRefundsEnabled(true);
    }

    public function addSecondGeneration(string $environment, string $invoiceId): void
    {
        $this->attempts[2] = [
            'order_id' => 42, 'generation' => 2, 'method_id' => 17, 'environment' => $environment, 'project_id' => 'prj_fixture',
            'external_order_id' => self::INVOICE_ORDER . '_g2', 'invoice_id' => $invoiceId,
            'status' => 'awaiting_client', 'review_reason' => null, 'amount' => '12.34000', 'currency' => 'EUR',
            'payment_url' => 'https://checkout.paymos.io/invoice/' . $invoiceId,
        ];
    }

    public function setAttemptAmountAndCurrency(string $amount, string $currency): void
    {
        $this->attempt['amount'] = $amount;
        $this->attempt['currency'] = $currency;
        $this->attempts[1]['amount'] = $amount;
        $this->attempts[1]['currency'] = $currency;
    }

    public function setRefundsEnabled(bool $enabled): void
    {
        $this->setCredentials($enabled, $enabled ? 1 : null);
    }

    public function setCredentials(bool $refundsEnabled, ?int $contractVersion = 1, array $capabilities = ['invoice_refunds_v1']): void
    {
        $environments = [];
        foreach (['sandbox' => 'test', 'live' => 'live'] as $environment => $prefix) {
            $environments[$environment] = [
                'api_key' => "pk_{$prefix}_fixture", 'api_secret' => "sk_{$prefix}_fixture", 'project_id' => 'prj_fixture',
                'webhook_secret' => "whsec_{$prefix}_fixture", 'capabilities' => $capabilities,
                'refund_contract_version' => $contractVersion, 'refunds_enabled' => $refundsEnabled,
            ];
        }
        $this->credentials = AesGcmEnvelope::seal(['plugin' => 'hikashop', 'source_url' => self::SITE, 'environments' => $environments],
            self::SECRET . "\n" . self::INSTALLATION, 'paymos-hikashop-v1:17:credentials');
    }

    public function payload(): array
    {
        $intent = end($this->intents);
        return json_decode($intent['payload'], true, 64, JSON_THROW_ON_ERROR);
    }

    public function event(array $overrides = []): WebhookEvent
    {
        $request = $this->posts[0] ?? ['external_order_id' => null];
        return new WebhookEvent(['event_id' => 'evt_fixture', 'event_type' => 'withdrawal.completed', 'version' => 1,
            'data' => array_replace(['invoice_id' => self::INVOICE, 'withdrawal_id' => 'wd_fixture', 'project_id' => 'prj_fixture',
                'is_test' => true, 'external_order_id' => $request['external_order_id']], $overrides)]);
    }

    public function project(int $orderId, string $status, array $history): void
    {
        TestCase::assertSame(42, $orderId);
        TestCase::assertNotNull($this->transaction);
        TestCase::assertSame(0, $history['notified']);
        $this->orders[$orderId]['order_status'] = $status;
        ++$this->stock;
        ++$this->nativeWrites;
        $this->history($orderId, $status, $history);
        if ($this->failNativeWrite) {
            $this->failNativeWrite = false;
            throw new \RuntimeException('fixture failure after native write');
        }
    }

    public function request($method, $url, array $headers, $body, $timeoutSeconds): HttpResponse
    {
        TestCase::assertNull($this->transaction);
        $path = parse_url($url, PHP_URL_PATH);
        preg_match('~\AHMAC-SHA256 ([^:]+):~', $headers['Authorization'] ?? '', $authorization);
        $this->requests[] = ['method' => $method, 'path' => $path, 'key' => $authorization[1] ?? null];
        if ($method === 'POST' && $path === '/v1/refunds') {
            TestCase::assertSame('unknown', $this->payload()['cash_state']);
            $request = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            TestCase::assertSame(['invoice_id', 'mode', 'external_order_id'], array_keys($request));
            TestCase::assertSame(self::INVOICE, $request['invoice_id']);
            $this->posts[] = $request;
            if ($this->refundWindowExpired) {
                return new HttpResponse(409, json_encode([
                    'type' => 'https://paymos.io/docs/errors/codes#refund_window_expired', 'title' => 'Conflict',
                    'status' => 409, 'detail' => 'The invoice refund window has closed.', 'code' => 'refund_window_expired',
                ], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/problem+json']);
            }
            $withdrawalId = $this->withdrawals[$request['external_order_id']]
                ?? ($this->withdrawals === [] ? 'wd_fixture' : 'wd_fixture_' . (count($this->withdrawals) + 1));
            $this->withdrawals[$request['external_order_id']] = $withdrawalId;
            if ($this->loseNextPost) {
                $this->loseNextPost = false;
                throw new \RuntimeException('fixture lost POST response');
            }

            return self::response(['withdrawal_id' => $withdrawalId]);
        }
        if ($method === 'GET' && preg_match('~\A/v1/refunds/(wd_fixture(?:_[0-9]+)?)\z~', (string) $path, $matches) === 1) {
            if ($this->loseNextGet) {
                $this->loseNextGet = false;
                throw new \RuntimeException('fixture lost GET response');
            }
            if ($this->refundGetDenials !== []) {
                $denied = array_shift($this->refundGetDenials);
                return new HttpResponse($denied, json_encode([
                    'type' => 'https://paymos.io/docs/errors/codes#fixture_denied', 'title' => 'Denied',
                    'status' => $denied, 'detail' => 'The fixture denied this read.', 'code' => 'fixture_denied',
                ], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/problem+json']);
            }

            $withdrawalId = $matches[1];
            $request = null;
            foreach ($this->posts as $candidate) {
                if (($this->withdrawals[$candidate['external_order_id']] ?? null) === $withdrawalId) {
                    $request = $candidate;
                }
            }
            $request ??= end($this->posts);
            return self::response($request + ['withdrawal_id' => $withdrawalId, 'project_id' => 'prj_fixture',
                'status' => $this->refundStatus, 'amount' => $request['mode'] === 'overpayment' ? '1.1' : '7.5',
                'is_test' => true, 'currency' => 'USDT', 'network' => 'TRON',
                'first_sender' => self::RECIPIENT, 'destination_address' => self::RECIPIENT]);
        }
        if ($method === 'GET' && $path === '/v1/invoices/' . self::INVOICE) {
            if ($this->loseNextInvoiceGet) {
                $this->loseNextInvoiceGet = false;
                throw new \RuntimeException('fixture lost invoice GET response');
            }
            if ($this->invoiceResponse !== null) {
                return $this->invoiceResponse;
            }
            $invoice = ['invoice_id' => self::INVOICE, 'project_id' => $this->invoiceProject,
                'is_test' => true, 'is_final' => true, 'status' => $this->invoiceStatus,
                'order' => ['external_id' => self::INVOICE_ORDER, 'amount' => rtrim(rtrim($this->attempt['amount'], '0'), '.'), 'currency' => $this->attempt['currency']],
                'payment' => ['currency' => 'USDT', 'network' => 'TRON', 'chain_id' => 728126428,
                    'expected' => '7.5', 'paid' => $this->invoiceStatus === 'paid_over' ? '8.6' : '7.5', 'remaining' => '0']];
            if ($this->refundSummary !== null) {
                $invoice['refund_summary'] = $this->refundSummary;
            }

            return self::response($invoice);
        }

        throw new \LogicException('Unexpected mock Paymos request: ' . $method . ' ' . $path);
    }

    public function query(): mixed
    {
        $sql = $this->sql;
        $this->queries[] = $sql;
        $this->monitor?->startQuery($sql);
        $this->affected = 0;
        try {
            return match (true) {
                $sql === 'START TRANSACTION' => $this->begin(),
                $sql === 'COMMIT' => $this->commit(),
                $sql === 'ROLLBACK' => $this->rollback(),
                preg_match('/\ASELECT (?:GET_LOCK|RELEASE_LOCK|IS_USED_LOCK)\(/', $sql) === 1 => 1,
                str_contains($sql, 'information_schema.TABLES') => 6,
                str_contains($sql, 'hikashop_paymos_installation') => self::INSTALLATION,
                str_contains($sql, 'hikashop_paymos_connection') => str_contains($sql, 'WHERE credentials_envelope IS NOT NULL')
                    ? [['method_id' => 17]]
                    : [
                        'method_id' => 17, 'mode' => $this->mode, 'credentials_envelope' => $this->credentials,
                        'device_user_id' => null, 'device_expires_at' => null, 'device_poll_at' => null,
                    ],
                str_contains($sql, 'hikashop_paymos_event') => $this->eventQuery($sql),
                str_contains($sql, 'hikashop_paymos_attempt') => $this->attemptQuery($sql),
                str_contains($sql, 'hikashop_paymos_effect') => ['marker' => $this->paymentMarker],
                str_contains($sql, 'hikashop_paymos_refund_projection') => $this->projectionQuery($sql),
                str_contains($sql, 'hikashop_paymos_refund') => $this->intentQuery($sql),
                str_contains($sql, 'hikashop_history') => $this->historyQuery($sql),
                str_contains($sql, 'hikashop_orderstatus') => 1,
                str_contains($sql, 'hikashop_order') => $this->orders[(int) self::field($sql, 'order_id')] ?? null,
                str_contains($sql, 'hikashop_payment') => ['payment_id' => 17, 'payment_type' => 'paymos', 'payment_published' => 1],
                str_contains($sql, 'hikashop_currency') => $this->currencyQuery($sql),
                str_contains($sql, 'hikashop_config') => $this->configRows,
                default => throw new \LogicException('Unexpected database query: ' . $sql),
            };
        } finally {
            $this->monitor?->stopQuery();
        }
    }

    private function currencyQuery(string $sql): mixed
    {
        if (str_starts_with($sql, 'SELECT currency_code FROM')) {
            $id = (int) self::field($sql, 'currency_id');
            return $this->currencies[$id]['currency_code'] ?? null;
        }
        if (preg_match('/WHERE currency_id = (\d+)/', $sql, $match)) {
            return $this->currencies[(int) $match[1]] ?? null;
        }
        $code = self::field($sql, 'currency_code');
        $publishedOnly = str_contains($sql, 'currency_published = 1');
        $matches = array_values(array_filter($this->currencies, static function (array $row) use ($code, $publishedOnly): bool {
            return strcasecmp((string) $row['currency_code'], (string) $code) === 0
                && (!$publishedOnly || (int) ($row['currency_published'] ?? 0) === 1);
        }));
        usort($matches, static fn (array $a, array $b): int => ($a['currency_id'] ?? 0) <=> ($b['currency_id'] ?? 0));
        return $matches[0] ?? null;
    }

    private function begin(): bool
    {
        TestCase::assertNull($this->transaction);
        $this->transaction = [$this->orders, $this->intents, $this->projections, $this->histories, $this->attempt, $this->attempts,
            $this->nativeWrites, $this->stock];
        return true;
    }

    private function commit(): bool
    {
        $this->transaction = null;
        return true;
    }

    private function rollback(): bool
    {
        [$this->orders, $this->intents, $this->projections, $this->histories, $this->attempt, $this->attempts,
            $this->nativeWrites, $this->stock] = $this->transaction;
        return $this->commit();
    }

    private function attemptQuery(string $sql): mixed
    {
        if (str_starts_with($sql, 'UPDATE')) {
            $reason = self::field($sql, 'review_reason');
            $generation = (int) (self::field($sql, 'generation') ?? 1);
            if (isset($this->attempts[$generation])) {
                $this->attempts[$generation]['review_reason'] = $reason;
            }
            if ($generation === 1) {
                $this->attempt['review_reason'] = $reason;
            }
            return true;
        }
        $where = self::fields(explode(' WHERE ', $sql, 2)[1]);
        $candidates = $this->attempts;
        if (str_contains($sql, 'ORDER BY generation DESC')) {
            krsort($candidates);
        }
        foreach ($candidates as $row) {
            $matches = true;
            foreach ($where as $key => $value) {
                if ((string) ($row[$key] ?? '') !== (string) $value) {
                    $matches = false;
                    break;
                }
            }
            if ($matches) {
                return $row;
            }
        }

        return null;
    }

    private function intentQuery(string $sql): mixed
    {
        if (str_starts_with($sql, 'INSERT')) {
            $row = self::fields($sql) + ['seq' => ++$this->nextSeq, 'withdrawal_id' => null, 'poll_count' => 0];
            $this->intents[$row['operation_id']] = $row;
            return true;
        }
        [$statement, $where] = explode(' WHERE ', $sql, 2);
        $match = self::fields($where);
        $rows = array_values(array_filter($this->intents, static function (array $row) use ($match): bool {
            return array_intersect_assoc($row, $match) === $match;
        }));
        if (str_starts_with($sql, 'UPDATE')) {
            foreach ($rows as $row) {
                if (str_contains($where, 'withdrawal_id IS NULL') && $row['withdrawal_id'] !== null) {
                    continue;
                }
                $row = array_replace($row, self::fields($statement));
                if (str_contains($statement, 'poll_count = poll_count + 1')) {
                    ++$row['poll_count'];
                }
                $this->intents[$row['operation_id']] = $row;
                ++$this->affected;
            }
            return true;
        }

        if (str_contains($sql, 'ORDER BY created_at DESC, seq DESC, operation_id DESC')) {
            usort($rows, static fn (array $a, array $b): int =>
                [(int) ($b['created_at'] ?? 0), (int) ($b['seq'] ?? 0), (string) ($b['operation_id'] ?? '')]
                <=> [(int) ($a['created_at'] ?? 0), (int) ($a['seq'] ?? 0), (string) ($a['operation_id'] ?? '')]
            );
        }

        return str_contains($sql, ' LIMIT ') || str_starts_with($sql, 'SELECT poll_count') ? ($rows[0] ?? null) : $rows;
    }

    private function projectionQuery(string $sql): mixed
    {
        $operation = self::field($sql, 'operation_id');
        if (str_starts_with($sql, 'INSERT')) {
            TestCase::assertNotNull($this->transaction);
            TestCase::assertArrayNotHasKey($operation, $this->projections);
            $this->projections[$operation] = self::fields($sql);
            return true;
        }

        return $this->projections[$operation] ?? null;
    }

    private function historyQuery(string $sql): mixed
    {
        $fields = self::fields($sql);
        $orderId = $fields['history_order_id'];
        $marker = $fields['history_data'];
        if (str_starts_with($sql, 'INSERT')) {
            TestCase::assertNotNull($this->transaction);
            $this->history($orderId, $fields['history_new_status'], ['amount' => $fields['history_amount'],
                'notified' => $fields['history_notified'], 'data' => $marker, 'type' => $fields['history_type']]);
            return true;
        }

        return array_values(array_filter($this->histories, static fn (array $history): bool =>
            $history['history_order_id'] === $orderId && $history['history_data'] === $marker));
    }

    private function eventQuery(string $sql): mixed
    {
        if (str_starts_with($sql, 'INSERT')) {
            if (preg_match("/VALUES \(\d+, '([^']+)', '([^']+)', (\d+), (\d+), 0\)/", $sql, $m)) {
                $this->events[$m[1]] ??= [
                    'token' => $m[2],
                    'lease_until' => (int) $m[3],
                    'expires_at' => (int) $m[4],
                    'committed' => 0,
                ];
            }
            return true;
        }
        if (!preg_match("/event_id = '([^']+)'/", $sql, $idMatch)) {
            return true;
        }
        $id = $idMatch[1];
        $row = $this->events[$id] ?? null;
        if (str_starts_with($sql, 'SELECT token')) {
            return ($row !== null && $row['committed'] === 0) ? $row['token'] : null;
        }
        if (str_starts_with($sql, 'SELECT committed')) {
            return ($row !== null && $row['committed'] === 1 && $row['expires_at'] > time()) ? 1 : null;
        }
        if (str_contains($sql, 'SET committed = 1')) {
            TestCase::assertNotNull($this->transaction);
            if ($row !== null && $row['committed'] === 0 && str_contains($sql, "token = '" . $row['token'] . "'")
                && $row['lease_until'] > time()) {
                $this->events[$id]['committed'] = 1;
                $this->affected = 1;
            }
            return true;
        }
        if (str_starts_with($sql, 'DELETE')) {
            if ($row !== null && $row['committed'] === 0 && str_contains($sql, "token = '" . $row['token'] . "'")) {
                unset($this->events[$id]);
            }
            return true;
        }
        return true;
    }

    private function history(int $orderId, string $status, array $history): void
    {
        $id = count($this->histories) + 1;
        $this->histories[$id] = ['history_id' => $id, 'history_order_id' => $orderId, 'history_new_status' => $status,
            'history_notified' => $history['notified'], 'history_amount' => $history['amount'], 'history_data' => $history['data'],
            'history_type' => $history['type'], 'history_payment_method' => 'paymos'];
    }

    private static function field(string $sql, string $name): int|string|null
    {
        return self::fields($sql)[$name] ?? null;
    }

    private static function fields(string $sql): array
    {
        preg_match_all("/\b([a-z_]+) = ('(?:''|[^'])*'|[0-9]+)/i", $sql, $matches, PREG_SET_ORDER);
        $fields = [];
        foreach ($matches as [, $key, $value]) {
            $fields[$key] = $value[0] === "'" ? str_replace("''", "'", substr($value, 1, -1)) : (int) $value;
        }

        return $fields;
    }

    private static function response(array $payload): HttpResponse
    {
        return new HttpResponse(200, json_encode($payload, JSON_THROW_ON_ERROR), []);
    }
}
