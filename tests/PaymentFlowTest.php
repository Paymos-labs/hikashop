<?php

// SPDX-License-Identifier: GPL-2.0-or-later
// Copyright (c) 2026 Paymos

declare(strict_types=1);

namespace PaymosHikaShop\Tests;

use Joomla\Database\Mysqli\MysqliDriver;
use Paymos\Client;
use Paymos\ClientConfig;
use Paymos\Http\HttpResponse;
use Paymos\Http\TransportInterface;
use Paymos\Plugin\AesGcmEnvelope;
use Paymos\Webhook\WebhookEvent;
use PaymosHikaShop\ConnectAdmin;
use PaymosHikaShop\Payments;
use PaymosHikaShop\RefundAdapter;
use PaymosHikaShop\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

defined('_JEXEC') || define('_JEXEC', 1);

final class PaymentFlowTest extends TestCase
{
    public function testUnknownCreateRetryKeepsCommittedIntentAndExactSavedAmount(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $transport->queue(function (array $request) use ($fixture): never {
            self::assertNull($fixture->transaction);
            self::assertCount(1, $fixture->attempts);
            self::assertSame('creating', $fixture->attempts[1]['status']);
            self::assertSame('12.34', $request['amount']);
            self::assertSame('EUR', $request['currency']);
            self::assertSame($fixture->attempts[1]['external_order_id'], $request['external_order_id']);
            throw new \RuntimeException('fixture timeout');
        });
        $this->assertFailure('fixture timeout', fn () => $payments->start(42, 17));

        $fixture->respond($transport, 'awaiting_client');
        $url = $payments->start(42, 17);
        self::assertSame('https://checkout.paymos.io/invoice/inv_fixture_1', $url);
        self::assertSame($transport->requests[0]['body'], $transport->requests[1]['body']);

        $fixture->respond($transport, 'awaiting_client');
        self::assertSame($url, $payments->start(42, 17));
        self::assertSame(['POST', 'POST', 'GET'], array_column($transport->requests, 'method'));
        self::assertCount(1, $fixture->attempts);
        self::assertSame('created', $fixture->order['order_status']);
        self::assertSame([], $fixture->history);
    }

    public function testDefinitiveMinorUnitRejectionDoesNotReuseOrRoundTheBadAmount(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->order['order_full_price'] = '12.34500';
        $transport->queue(self::minorUnitError());
        $this->assertFailure('paymos_invalid_invoice_amount', fn () => $payments->start(42, 17));

        self::assertSame('12.345', $transport->requests[0]['body']['amount']);
        self::assertSame('rejected', $fixture->attempts[1]['status']);
        self::assertNull($fixture->attempts[1]['invoice_id']);
        $this->assertFailure('paymos_invalid_invoice_amount', fn () => $payments->start(42, 17));
        self::assertCount(1, $transport->requests);

        $fixture->order['order_full_price'] = '12.34000';
        $fixture->respond($transport, 'awaiting_client', 2);
        self::assertSame('https://checkout.paymos.io/invoice/inv_fixture_2', $payments->start(42, 17));
        self::assertSame('12.34', $transport->requests[1]['body']['amount']);
        self::assertNotSame($transport->requests[0]['body']['external_order_id'], $transport->requests[1]['body']['external_order_id']);
    }

    public function testLostCreateOutcomeCannotBeClearedByARejectedRetryOrChangedSnapshot(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $transport->queue(static function (): never {
            throw new \RuntimeException('fixture timeout');
        });
        $this->assertFailure('fixture timeout', fn () => $payments->start(42, 17));
        $transport->queue(self::minorUnitError());
        $this->assertFailure('paymos_invalid_invoice_amount', fn () => $payments->start(42, 17));
        self::assertSame('creating', $fixture->attempts[1]['status']);

        $fixture->order['order_full_price'] = '12.35000';
        $this->assertFailure('paymos_attempt_open', fn () => $payments->start(42, 17));
        self::assertCount(2, $transport->requests);
        self::assertCount(1, $fixture->attempts);
        self::assertNull($fixture->attempts[1]['invoice_id']);
    }

    public function testReplacementUsesOriginalEnvironmentAndClosesOldInvoiceBeforeTheNewPost(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $fixture->mode = 'live';
        $fixture->respond($transport, 'awaiting_client');
        $transport->queue(PaymentTransportFixture::response(['status' => 'cancelled']));
        $fixture->respond($transport, 'awaiting_client', 2);

        self::assertSame('https://checkout.paymos.io/invoice/inv_fixture_2', $payments->start(42, 17));
        self::assertSame('cancelled', $fixture->attempts[1]['status']);
        self::assertSame('live', $fixture->attempts[2]['environment']);
        self::assertSame(
            ['/v1/invoices', '/v1/invoices/inv_fixture_1', '/v1/invoices/inv_fixture_1/cancel', '/v1/invoices'],
            array_column($transport->requests, 'path')
        );
        self::assertSame(
            ['pk_test_fixture', 'pk_test_fixture', 'pk_test_fixture', 'pk_live_fixture'],
            array_column($transport->requests, 'key')
        );
    }

    public function testAnOpenPreviousInvoiceBlocksAChangedAmount(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $fixture->order['order_full_price'] = '12.35000';
        $fixture->respond($transport, 'awaiting_payment');
        $transport->queue(new HttpResponse(409, '{}', []));
        $fixture->respond($transport, 'awaiting_payment');

        $this->assertFailure('paymos_previous_invoice_unresolved', fn () => $payments->start(42, 17));
        self::assertCount(1, $fixture->attempts);
        self::assertCount(4, $transport->requests);
    }

    public function testLateMoneyOnAnInvoiceThatExpiresDuringReplacementBlocksTheNextCharge(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $fixture->order['order_full_price'] = '12.35000';
        $fixture->respond($transport, 'awaiting_payment');
        $transport->queue(new HttpResponse(409, '{}', []));
        $fixture->respond($transport, 'expired', 1, ['paid_late_at' => time()]);
        $fixture->respond($transport, 'expired', 1, ['paid_late_at' => time()]);

        $this->assertFailure('paymos_payment_needs_review', fn () => $payments->start(42, 17));
        self::assertCount(1, $fixture->attempts);
        self::assertSame('expired', $fixture->attempts[1]['status']);
        self::assertSame('paymos_paid_late', $fixture->attempts[1]['review_reason']);
        self::assertSame(['POST', 'GET', 'POST', 'GET', 'GET'], array_column($transport->requests, 'method'));
        self::assertSame('created', $fixture->order['order_status']);
    }

    public function testUntrustedHostedUrlNeverReachesTheOrderOrBuyer(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->respond($transport, 'awaiting_client', 1, ['payment_url' => 'https://evil.example/invoice/inv_fixture_1']);

        $this->assertFailure('paymos_invalid_invoice_response', fn () => $payments->start(42, 17));
        self::assertNull($fixture->attempts[1]['invoice_id']);
        self::assertNull($fixture->attempts[1]['payment_url']);
        self::assertFalse(Payments::trustedCheckoutUrl('https://checkout.paymos.io@evil.example/invoice/inv_fixture_1'));
        self::assertFalse(Payments::trustedCheckoutUrl('https://checkout.paymos.io:444/invoice/inv_fixture_1'));
        self::assertFalse(Payments::trustedCheckoutUrl('https://checkout.paymos.io/login'));
        self::assertFalse(Payments::trustedCheckoutUrl('https://checkout.paymos.io/invoice/inv_other', 'inv_fixture_1'));
    }

    public function testSignedPaidEventAndTwoKindsOfReplayProjectExactlyOneOrderAndHistory(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        self::assertSame('created', $fixture->order['order_status']);

        $fixture->respond($transport, 'paid');
        $event = $this->event($fixture, 'evt_paid', 'paid');
        self::assertSame(200, $payments->webhook(...$event));
        self::assertSame(200, $payments->webhook(...$event));
        self::assertCount(2, $transport->requests);

        // HikaShop can advance the confirmed order independently after fulfilment.
        $fixture->order['order_status'] = 'shipped';
        $fixture->respond($transport, 'paid_over');
        self::assertSame(200, $payments->webhook(...$this->event($fixture, 'evt_over', 'paid_over')));
        self::assertSame('shipped', $fixture->order['order_status']);
        self::assertSame('paid_over', $fixture->attempts[1]['status']);
        self::assertNull($fixture->attempts[1]['review_reason']);
        self::assertSame(1, $fixture->projections);
        self::assertCount(1, $fixture->history);
        self::assertCount(1, $fixture->effects);
        self::assertSame(1, $fixture->events['evt_paid']['committed']);
        self::assertSame(1, $fixture->events['evt_over']['committed']);
    }

    public function testForgedWrongProjectAndWrongEnvironmentEventsMakeNoReverseCalls(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);

        [$raw, $signature, $now] = $this->event($fixture, 'evt_forged', 'paid');
        self::assertSame(401, $payments->webhook($raw . ' ', $signature, $now));
        self::assertSame(400, $payments->webhook(...$this->event($fixture, 'evt_wrong_project', 'paid', ['project_id' => 'prj_other'])));
        self::assertSame(400, $payments->webhook(...$this->event($fixture, 'evt_wrong_environment', 'paid', [], 'live')));
        self::assertSame(400, $payments->webhook(...$this->event($fixture, 'evt_false_test', 'paid', ['is_test' => 'true'])));
        self::assertSame(400, $payments->webhook(str_repeat('x', Payments::MAX_WEBHOOK_BYTES + 1), $signature, $now));
        self::assertSame(401, $payments->webhook($raw, $signature, $now + 301));
        self::assertCount(1, $transport->requests);
        self::assertSame([], $fixture->events);
        self::assertSame('created', $fixture->order['order_status']);
    }

    public function testUnderpaymentAndOutOfOrderPaidNoticeDoNotFulfill(): void
    {
        [$payments, $fixture, $transport] = $this->scenario(refundContract: true);
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $fixture->respond($transport, 'underpaid');
        self::assertSame(200, $payments->webhook(...$this->event($fixture, 'evt_under', 'underpaid')));
        $fixture->respond($transport, 'underpaid');
        self::assertSame(200, $payments->webhook(...$this->event($fixture, 'evt_stale_paid', 'paid')));
        self::assertSame('underpaid', $fixture->attempts[1]['status']);
        self::assertSame('created', $fixture->order['order_status']);
        self::assertSame(0, $fixture->projections);
        self::assertSame(['/v1/invoices', '/v1/invoices/inv_fixture_1', '/v1/invoices/inv_fixture_1'],
            array_column($transport->requests, 'path'));
    }

    public function testReverseReadWithForeignBindingFlagsManualReviewCommitsDedupAndReturns200(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $fixture->respond($transport, 'paid', 1, ['project_id' => 'prj_other']);

        $event = $this->event($fixture, 'evt_wrong_reverse', 'paid');
        self::assertSame(200, $payments->webhook(...$event));
        self::assertSame(1, $fixture->events['evt_wrong_reverse']['committed']);
        self::assertSame('paymos_reverse_verification_failed', $fixture->attempts[1]['review_reason']);
        self::assertSame(0, $fixture->projections);
        self::assertSame('created', $fixture->order['order_status']);

        // Replay is deduplicated with 0 additional API calls.
        $callsAfterFirst = count($transport->requests);
        self::assertSame(200, $payments->webhook(...$event));
        self::assertCount($callsAfterFirst, $transport->requests);
    }

    #[TestWith(['order_full_price', '12.35000', 'paymos_native_order_changed', 'paid', true])]
    #[TestWith(['order_status', 'cancelled', 'paymos_native_status_changed', 'paid_over', false])]
    public function testRestoredNativeOrderClearsItsTransientReviewAfterVerifiedPayment(
        string $field,
        string $mismatch,
        string $reason,
        string $paidStatus,
        bool $reconcile
    ): void {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $original = $fixture->order[$field];
        $fixture->order[$field] = $mismatch;
        $fixture->respond($transport, $paidStatus);
        $review = $this->event($fixture, 'evt_changed_order', $paidStatus);

        self::assertSame(200, $payments->webhook(...$review));
        self::assertSame($reason, $fixture->attempts[1]['review_reason']);
        self::assertSame($mismatch, $fixture->order[$field]);
        self::assertSame(0, $fixture->projections);
        self::assertSame([], $fixture->effects);

        $fixture->order[$field] = $original;
        self::assertSame(200, $payments->webhook(...$review));
        self::assertSame($reason, $fixture->attempts[1]['review_reason']);
        self::assertSame('created', $fixture->order['order_status']);
        self::assertCount(2, $transport->requests);

        $fixture->respond($transport, $paidStatus);
        if ($reconcile) {
            self::assertSame($paidStatus, $payments->reconcile(42, 17));
        } else {
            self::assertSame(200, $payments->webhook(...$this->event($fixture, 'evt_recovered_payment', $paidStatus)));
        }
        self::assertSame('confirmed', $fixture->order['order_status']);
        self::assertNull($fixture->attempts[1]['review_reason']);

        $fixture->respond($transport, $paidStatus);
        $duplicate = $this->event($fixture, 'evt_duplicate_recovered_payment', $paidStatus);
        self::assertSame(200, $payments->webhook(...$duplicate));
        self::assertSame(200, $payments->webhook(...$duplicate));
        self::assertSame($paidStatus, $fixture->attempts[1]['status']);
        self::assertNull($fixture->attempts[1]['review_reason']);
        self::assertSame(1, $fixture->projections);
        self::assertCount(1, $fixture->effects);
        self::assertCount(1, $fixture->history);
    }

    #[TestWith(['shipped', true])]
    #[TestWith(['cancelled', false])]
    #[TestWith(['refunded', false])]
    public function testExistingPaidEffectClearsTransientReviewOnlyForAPaidNativeStatus(string $nativeStatus, bool $expectClear): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $fixture->respond($transport, 'paid');
        self::assertSame('paid', $payments->reconcile(42, 17));

        $fixture->order['order_status'] = $nativeStatus;
        $fixture->order['order_full_price'] = '12.35000';
        $fixture->respond($transport, 'paid');
        self::assertSame('review', $payments->reconcile(42, 17));
        self::assertSame('paymos_native_order_changed', $fixture->attempts[1]['review_reason']);

        $fixture->order['order_full_price'] = '12.34000';
        $fixture->respond($transport, 'paid');
        self::assertSame($expectClear ? 'paid' : 'review', $payments->reconcile(42, 17));
        self::assertSame($expectClear ? null : 'paymos_native_order_changed', $fixture->attempts[1]['review_reason']);
        self::assertSame($nativeStatus, $fixture->order['order_status']);
        self::assertSame(1, $fixture->projections);
        self::assertCount(1, $fixture->effects);
        self::assertCount(1, $fixture->history);
    }

    public function testLateMoneyOnPreviousInvoiceOnlyFlagsTheOrderForReview(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $fixture->respond($transport, 'expired');
        $fixture->respond($transport, 'awaiting_client', 2);
        $payments->start(42, 17);
        $fixture->respond($transport, 'expired', 1, ['paid_late_at' => time()]);

        self::assertSame(200, $payments->webhook(...$this->event($fixture, 'evt_paid_late', 'expired', [], 'sandbox', 'invoice.paid_late')));
        self::assertSame('paymos_paid_late', $fixture->attempts[1]['review_reason']);
        self::assertSame('paymos_previous_attempt_paid', $fixture->attempts[2]['review_reason']);
        self::assertSame('awaiting_client', $fixture->attempts[2]['status']);
        self::assertSame('created', $fixture->order['order_status']);
        $this->assertFailure('paymos_payment_needs_review', fn () => $payments->start(42, 17));
    }

    public function testFailedEventCommitRollsBackNativeStatusAndHistoryThenRetriesSafely(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $fixture->respond($transport, 'paid');
        $fixture->respond($transport, 'paid');
        $fixture->failNextEventCommit = true;
        $event = $this->event($fixture, 'evt_retry', 'paid');

        self::assertSame(503, $payments->webhook(...$event));
        self::assertSame('created', $fixture->order['order_status']);
        self::assertSame('awaiting_client', $fixture->attempts[1]['status']);
        self::assertSame([], $fixture->history);
        self::assertSame([], $fixture->effects);
        self::assertSame([], $fixture->events);

        self::assertSame(200, $payments->webhook(...$event));
        self::assertSame('confirmed', $fixture->order['order_status']);
        self::assertCount(1, $fixture->history);
        self::assertCount(1, $fixture->effects);
        self::assertSame(1, $fixture->events['evt_retry']['committed']);
    }

    public function testMissingNativeMarkerRollsBackAndStopsAutomaticProjection(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->omitHistory = true;
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $fixture->respond($transport, 'paid');
        $fixture->respond($transport, 'paid');

        self::assertSame(200, $payments->webhook(...$this->event($fixture, 'evt_missing_history', 'paid')));
        self::assertSame(200, $payments->webhook(...$this->event($fixture, 'evt_review_again', 'paid')));
        self::assertSame('created', $fixture->order['order_status']);
        self::assertSame('paymos_native_projection_unverified', $fixture->attempts[1]['review_reason']);
        self::assertSame(1, $fixture->projections);
        self::assertSame([], $fixture->effects);
    }

    public function testKnownInvoiceCanBeReconciledThroughTheSameProjection(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $this->assertFailure('paymos_attempt_missing', fn () => $payments->reconcile(42, 18));
        self::assertCount(1, $transport->requests);
        $fixture->respond($transport, 'paid');
        self::assertSame('paid', $payments->reconcile(42, 17));
        self::assertSame('confirmed', $fixture->order['order_status']);
        self::assertCount(1, $fixture->history);
    }

    public function testUnboundRefundReviewBlocksDelayedPaymentAndReconciliation(): void
    {
        [$payments, $fixture, $transport, $store] = $this->scenario(refundContract: true);
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $store->withOrderLock(42, static fn () => $store->recordAttemptState(42, 1, 'awaiting_client', 'paymos_refund_unbound'));

        $fixture->respond($transport, 'paid');
        self::assertSame(200, $payments->webhook(...$this->event($fixture, 'evt_paid_after_refund', 'paid')));
        self::assertSame('created', $fixture->order['order_status']);
        self::assertSame(1, $fixture->events['evt_paid_after_refund']['committed']);
        self::assertSame('paymos_refund_unbound', $fixture->attempts[1]['review_reason']);

        $fixture->respond($transport, 'paid');
        self::assertSame('review', $payments->reconcile(42, 17));
        $this->assertFailure('paymos_payment_needs_review', fn () => $payments->start(42, 17));
        self::assertSame('paymos_refund_unbound', $fixture->attempts[1]['review_reason']);
        self::assertSame('created', $fixture->order['order_status']);
        self::assertSame(0, $fixture->projections);
        self::assertSame([], $fixture->history);
        self::assertSame([], $fixture->effects);
        self::assertSame(['POST', 'GET', 'GET'], array_column($transport->requests, 'method'));
    }

    public function testSignedUnboundOverpaymentCreationPromotesReviewBeforeRestoredOrderCanFulfill(): void
    {
        [$payments, $fixture, $transport] = $this->scenario(refundContract: true, wireRefundAdapter: true);
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $fixture->order['order_full_price'] = '12.35000';
        $fixture->respond($transport, 'paid_over');
        $fixture->respondRefunds($transport, []);
        self::assertSame(200, $payments->webhook(...$this->event($fixture, 'evt_initial_paid_over', 'paid_over')));
        self::assertSame('paymos_native_order_changed', $fixture->attempts[1]['review_reason']);
        self::assertSame('created', $fixture->order['order_status']);

        $withdrawal = $this->unboundOverpaymentEvent($fixture);
        self::assertSame(401, $payments->webhook($withdrawal[0] . "\n", $withdrawal[1], $withdrawal[2]));
        self::assertSame('paymos_native_order_changed', $fixture->attempts[1]['review_reason']);
        self::assertSame(200, $payments->webhook(...$withdrawal));
        self::assertSame(1, $fixture->events['evt_unbound_overpayment']['committed']);
        self::assertCount(3, $transport->requests);

        $fixture->order['order_full_price'] = '12.34000';
        $fixture->respond($transport, 'paid_over');
        $fixture->respondRefunds($transport, []);
        $result = $payments->reconcile(42, 17);
        self::assertSame('created', $fixture->order['order_status']);
        self::assertSame('review', $result);
        self::assertSame('paymos_refund_unbound', $fixture->attempts[1]['review_reason']);
        self::assertSame(0, $fixture->projections);
        self::assertSame([], $fixture->effects);
        self::assertSame(['/v1/invoices', '/v1/invoices/inv_fixture_1', '/v1/refunds', '/v1/invoices/inv_fixture_1'],
            array_column($transport->requests, 'path'));
    }

    public function testUnboundWithdrawalPreservesHardProjectionReview(): void
    {
        [$payments, $fixture, $transport, $store] = $this->scenario(wireRefundAdapter: true);
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $store->withOrderLock(42, static fn () => $store->recordAttemptState(42, 1, 'paid_over', 'paymos_native_projection_unverified'));

        self::assertSame(200, $payments->webhook(...$this->unboundOverpaymentEvent($fixture)));
        self::assertSame('paymos_native_projection_unverified', $fixture->attempts[1]['review_reason']);
        self::assertSame('created', $fixture->order['order_status']);
        self::assertSame(0, $fixture->projections);
        self::assertSame(['/v1/invoices'], array_column($transport->requests, 'path'));
    }

    public function testCompletedFullRefundIsCheckedAgainstTheVerifiedInvoiceAfterLostCreate(): void
    {
        [$payments, $fixture, $transport] = $this->scenario(refundContract: true);
        $transport->queue(static function (): never {
            throw new \RuntimeException('fixture timeout');
        });
        $this->assertFailure('fixture timeout', fn () => $payments->start(42, 17));
        self::assertNull($fixture->attempts[1]['invoice_id']);
        $fixture->mode = 'live';
        $paid = $this->event($fixture, 'evt_completed_full_refund', 'paid');

        $fixture->failNextEventCommit = true;
        $fixture->respond($transport, 'paid');
        $fixture->respondRefunds($transport, [PaymentDatabaseFixture::refund('full')]);
        self::assertSame(503, $payments->webhook(...$paid));
        self::assertNull($fixture->attempts[1]['invoice_id']);
        self::assertNull($fixture->attempts[1]['review_reason']);
        self::assertArrayNotHasKey('evt_completed_full_refund', $fixture->events);

        $fixture->respond($transport, 'paid');
        $fixture->respondRefunds($transport, [PaymentDatabaseFixture::refund('full')]);
        self::assertSame(200, $payments->webhook(...$paid));
        self::assertSame(200, $payments->webhook(...$paid));
        self::assertSame('inv_fixture_1', $fixture->attempts[1]['invoice_id']);
        self::assertSame('paymos_full_refund_before_payment', $fixture->attempts[1]['review_reason']);
        self::assertSame(1, $fixture->events['evt_completed_full_refund']['committed']);
        self::assertSame('created', $fixture->order['order_status']);
        self::assertSame(0, $fixture->projections);
        self::assertSame([], $fixture->history);
        self::assertSame([], $fixture->effects);
        self::assertSame(['/v1/invoices', '/v1/invoices/inv_fixture_1', '/v1/refunds', '/v1/invoices/inv_fixture_1', '/v1/refunds'],
            array_column($transport->requests, 'path'));
        self::assertSame('pk_test_fixture', $transport->requests[4]['key']);
        self::assertSame('invoice_id=inv_fixture_1&limit=100&status=completed', $transport->requests[4]['query']);
    }

    public function testManualReconciliationBlocksFullRefundAndKeepsItsReviewReason(): void
    {
        [$payments, $fixture, $transport] = $this->scenario(refundContract: true);
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $fixture->respond($transport, 'paid_over');
        $fixture->respondRefunds($transport, [PaymentDatabaseFixture::refund('full'), PaymentDatabaseFixture::refund('overpayment')]);
        self::assertSame('review', $payments->reconcile(42, 17));
        self::assertSame('paymos_full_refund_before_payment', $fixture->attempts[1]['review_reason']);

        $fixture->respond($transport, 'paid_over');
        self::assertSame('review', $payments->reconcile(42, 17));
        $this->assertFailure('paymos_payment_needs_review', fn () => $payments->start(42, 17));
        self::assertSame('paymos_full_refund_before_payment', $fixture->attempts[1]['review_reason']);
        self::assertSame('created', $fixture->order['order_status']);
        self::assertSame([], $fixture->effects);
        self::assertSame(['/v1/invoices', '/v1/invoices/inv_fixture_1', '/v1/refunds', '/v1/invoices/inv_fixture_1'],
            array_column($transport->requests, 'path'));
    }

    public function testCompletedOverpaymentAllowsFirstNativePaymentAndReplayNeedsNoRefundSnapshot(): void
    {
        [$payments, $fixture, $transport] = $this->scenario(refundContract: true);
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $fixture->respond($transport, 'paid_over');
        $fixture->respondRefunds($transport, [PaymentDatabaseFixture::refund('overpayment')]);
        self::assertSame('paid_over', $payments->reconcile(42, 17));

        $fixture->respond($transport, 'paid_over');
        self::assertSame(200, $payments->webhook(...$this->event($fixture, 'evt_paid_over_after_reconcile', 'paid_over')));
        self::assertSame('confirmed', $fixture->order['order_status']);
        self::assertSame(1, $fixture->projections);
        self::assertNull($fixture->attempts[1]['review_reason']);
        self::assertSame(['/v1/invoices', '/v1/invoices/inv_fixture_1', '/v1/refunds', '/v1/invoices/inv_fixture_1'],
            array_column($transport->requests, 'path'));
    }

    #[DataProvider('invalidRefundSnapshots')]
    public function testUnusableRefundSnapshotReleasesCallbackForRetry(?array $page): void
    {
        [$payments, $fixture, $transport] = $this->scenario(refundContract: true);
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $event = $this->event($fixture, 'evt_refund_read_retry', 'paid');
        $fixture->respond($transport, 'paid');
        $transport->queue($page === null ? new HttpResponse(503, '{}', []) : PaymentTransportFixture::response($page));
        self::assertSame(503, $payments->webhook(...$event));
        self::assertArrayNotHasKey('evt_refund_read_retry', $fixture->events);
        self::assertSame('awaiting_client', $fixture->attempts[1]['status']);
        self::assertSame('created', $fixture->order['order_status']);
        self::assertSame([], $fixture->effects);

        $fixture->respond($transport, 'paid');
        $fixture->respondRefunds($transport, []);
        self::assertSame(200, $payments->webhook(...$event));
        self::assertSame(1, $fixture->projections);
        self::assertSame('confirmed', $fixture->order['order_status']);
    }

    public static function invalidRefundSnapshots(): iterable
    {
        $full = PaymentDatabaseFixture::refund('full');
        $overpayment = PaymentDatabaseFixture::refund('overpayment');
        foreach ([
            'foreign invoice' => ['invoice_id' => 'inv_other'],
            'foreign project' => ['project_id' => 'prj_other'],
            'foreign environment' => ['is_test' => false],
            'non-boolean environment' => ['is_test' => 'true'],
            'non-completed status' => ['status' => 'failed'],
            'non-final status' => ['is_final' => false],
            'unknown refund mode' => ['mode' => 'partial'],
            'invalid withdrawal type' => ['type' => 'withdrawal'],
            'invalid withdrawal id' => ['withdrawal_id' => 'inv_fixture_1'],
            'duplicate withdrawal id' => ['withdrawal_id' => $full['withdrawal_id']],
            'invalid external id' => ['external_order_id' => ''],
        ] as $case => $change) {
            // A valid full refund earlier on the page cannot hide a malformed later row.
            yield $case => [['items' => [$full, array_replace($overpayment, $change)], 'next_cursor' => null]];
        }
        yield 'unavailable' => [null];
        yield 'cursor missing' => [['items' => []]];
        yield 'paginated' => [['items' => [$full], 'next_cursor' => 'other-page']];
        yield 'items missing' => [['next_cursor' => null]];
        yield 'items map' => [['items' => ['refund' => $full], 'next_cursor' => null]];
        $oversized = array_map(static fn (int $i): array => array_replace($overpayment, [
            'withdrawal_id' => 'wdr_Fixture' . $i, 'external_order_id' => 'refund-fixture-' . $i,
        ]), range(1, 101));
        yield 'oversized page' => [['items' => $oversized, 'next_cursor' => null]];
    }

    public function testIncompleteRefundSnapshotStopsManualReconciliation(): void
    {
        [$payments, $fixture, $transport] = $this->scenario(refundContract: true);
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $fixture->respond($transport, 'paid');
        $transport->queue(PaymentTransportFixture::response(['items' => [], 'next_cursor' => 'other-page']));
        $this->assertFailure('paymos_refund_snapshot_invalid', fn () => $payments->reconcile(42, 17));
        self::assertSame('awaiting_client', $fixture->attempts[1]['status']);
        self::assertSame('created', $fixture->order['order_status']);
        self::assertSame([], $fixture->history);
        self::assertSame([], $fixture->effects);
    }

    public function testSignedEventCanBindAnInvoiceAfterTheCreateResponseWasLost(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $transport->queue(static function (): never {
            throw new \RuntimeException('fixture timeout');
        });
        $this->assertFailure('fixture timeout', fn () => $payments->start(42, 17));
        self::assertNull($fixture->attempts[1]['invoice_id']);
        $fixture->respond($transport, 'paid');

        self::assertSame(200, $payments->webhook(...$this->event($fixture, 'evt_before_binding', 'paid')));
        self::assertSame('inv_fixture_1', $fixture->attempts[1]['invoice_id']);
        self::assertSame('confirmed', $fixture->order['order_status']);
        self::assertCount(1, $fixture->effects);
    }

    public function testWithdrawalUsesTheSameReservationAndAnActiveLeaseIsNeverAcknowledged(): void
    {
        $calls = [];
        [$payments, $fixture, $transport] = $this->scenario(static function (WebhookEvent $event, string $environment) use (&$calls): void {
            $calls[] = [$event->id(), $environment];
        });
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        $event = $this->event($fixture, 'evt_refund', 'awaiting_client', [], 'sandbox', 'withdrawal.completed');
        $fixture->events['evt_refund'] = [
            'token' => 'another_worker', 'lease_until' => time() + 120, 'expires_at' => time() + 10000, 'committed' => 0,
        ];

        self::assertSame(503, $payments->webhook(...$event));
        self::assertSame([], $calls);
        self::assertSame('another_worker', $fixture->events['evt_refund']['token']);
        $fixture->events['evt_refund']['lease_until'] = time() - 1;

        self::assertSame(200, $payments->webhook(...$event));
        self::assertSame(200, $payments->webhook(...$event));
        self::assertSame([['evt_refund', 'sandbox']], $calls);
        self::assertSame(1, $fixture->events['evt_refund']['committed']);
        self::assertCount(1, $transport->requests);
        self::assertSame('created', $fixture->order['order_status']);
    }

    public function testSingleProductLineItemSendsProductsAndOmitsMissingDescription(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->order['order_full_price'] = '47.00000';
        $fixture->orderProducts = [[
            'order_product_id' => '1',
            'product_id' => '10',
            'order_product_name' => '<b>Studio</b> &amp; Pro',
            'order_product_quantity' => '2',
            'order_product_price' => '24.50000',
        ]];
        $fixture->products = [[
            'product_id' => '10',
            'product_parent_id' => '0',
            'product_description' => '<p>Line 1</p><p>Line 2</p>',
        ]];
        $fixture->respond($transport, 'awaiting_client');

        self::assertSame('https://checkout.paymos.io/invoice/inv_fixture_1', $payments->start(42, 17));
        $body = $transport->requests[0]['body'];
        self::assertSame('47', $body['amount']);
        self::assertSame('EUR', $body['currency']);
        self::assertSame([[
            'title' => 'Studio & Pro',
            'quantity' => 2,
            'unit_amount' => '24.5',
            'description' => "Line 1\nLine 2",
        ]], $body['products']);
        self::assertSame($body['products'], Store::decodeProductsJson($fixture->attempts[1]['products_json']));

        [$minimalPayments, $minimalFixture, $minimalTransport] = $this->scenario();
        $minimalFixture->order['order_full_price'] = '12.00000';
        $minimalFixture->orderProducts = [[
            'order_product_id' => '1',
            'product_id' => '20',
            'order_product_name' => 'Priority Support',
            'order_product_quantity' => '1',
            'order_product_price' => '12.00000',
        ]];
        $minimalFixture->products = [[
            'product_id' => '20',
            'product_parent_id' => '0',
            'product_description' => '<p>&nbsp;</p>',
        ]];
        $minimalFixture->respond($minimalTransport, 'awaiting_client');

        $minimalPayments->start(42, 17);
        self::assertSame([[
            'title' => 'Priority Support',
            'quantity' => 1,
            'unit_amount' => '12',
        ]], $minimalTransport->requests[0]['body']['products']);
    }

    public function testMultiItemCartIncludesVariantsAndPreservesNativeOrderTotal(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->order['order_full_price'] = '49.50000';
        $fixture->orderProducts = [
            [
                'order_product_id' => '1',
                'product_id' => '105',
                'order_product_name' => 'Canvas · Blue',
                'order_product_quantity' => '2',
                'order_product_price' => '15.00000',
            ],
            [
                'order_product_id' => '2',
                'product_id' => '200',
                'order_product_name' => 'Notebook',
                'order_product_quantity' => '1',
                'order_product_price' => '12.50000',
            ],
            [
                'order_product_id' => '3',
                'product_id' => '0',
                'order_product_name' => 'Gift Wrap',
                'order_product_quantity' => '1',
                'order_product_price' => '0.00000',
            ],
        ];
        $fixture->products = [
            ['product_id' => '105', 'product_parent_id' => '100', 'product_description' => ''],
            ['product_id' => '100', 'product_parent_id' => '0', 'product_description' => '<p>Giclée print</p>'],
        ];
        $fixture->respond($transport, 'awaiting_client');

        $payments->start(42, 17);
        $body = $transport->requests[0]['body'];
        self::assertSame('49.5', $body['amount']);
        self::assertSame([
            [
                'title' => 'Canvas · Blue',
                'quantity' => 2,
                'unit_amount' => '15',
                'description' => 'Giclée print',
            ],
            [
                'title' => 'Notebook',
                'quantity' => 1,
                'unit_amount' => '12.5',
            ],
            [
                'title' => 'Gift Wrap',
                'quantity' => 1,
                'unit_amount' => '0',
            ],
        ], $body['products']);

        [$fiftyPayments, $fiftyFixture, $fiftyTransport] = $this->scenario();
        $fiftyFixture->order['order_full_price'] = '50.00000';
        for ($i = 1; $i <= 50; $i++) {
            $fiftyFixture->orderProducts[] = [
                'order_product_id' => (string) $i,
                'product_id' => '0',
                'order_product_name' => 'Item ' . $i,
                'order_product_quantity' => '1',
                'order_product_price' => '1.00000',
            ];
        }
        $fiftyFixture->respond($fiftyTransport, 'awaiting_client');
        $fiftyPayments->start(42, 17);
        self::assertCount(50, $fiftyTransport->requests[0]['body']['products']);
    }

    #[DataProvider('invalidProductLineCases')]
    public function testInvalidLineItemOrOverFiftyItemsFallsBackAllOrNothingToAmountOnly(array $orderProducts): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->order['order_full_price'] = '42.50000';
        $fixture->orderProducts = $orderProducts;
        $fixture->respond($transport, 'awaiting_client');

        $payments->start(42, 17);
        $body = $transport->requests[0]['body'];
        self::assertSame('42.5', $body['amount']);
        self::assertSame('EUR', $body['currency']);
        self::assertArrayNotHasKey('products', $body);
        self::assertNull($fixture->attempts[1]['products_json']);
    }

    public static function invalidProductLineCases(): iterable
    {
        $valid = [
            'order_product_id' => '1',
            'product_id' => '0',
            'order_product_name' => 'Valid Item',
            'order_product_quantity' => '1',
            'order_product_price' => '20.00000',
        ];
        yield 'fractional quantity' => [[$valid, [
            'order_product_id' => '2', 'product_id' => '0', 'order_product_name' => 'Fabric',
            'order_product_quantity' => '1.5', 'order_product_price' => '10.00000',
        ]]];
        yield 'zero quantity' => [[$valid, [
            'order_product_id' => '2', 'product_id' => '0', 'order_product_name' => 'Zero Qty',
            'order_product_quantity' => '0', 'order_product_price' => '10.00000',
        ]]];
        yield 'negative unit price' => [[$valid, [
            'order_product_id' => '2', 'product_id' => '0', 'order_product_name' => 'Negative Price',
            'order_product_quantity' => '1', 'order_product_price' => '-5.00000',
        ]]];
        yield 'blank title' => [[$valid, [
            'order_product_id' => '2', 'product_id' => '0', 'order_product_name' => '<b>&nbsp;</b>',
            'order_product_quantity' => '1', 'order_product_price' => '10.00000',
        ]]];
        $fiftyOne = [];
        for ($i = 1; $i <= 51; $i++) {
            $fiftyOne[] = [
                'order_product_id' => (string) $i, 'product_id' => '0', 'order_product_name' => 'Item ' . $i,
                'order_product_quantity' => '1', 'order_product_price' => '1.00000',
            ];
        }
        yield '51 items' => [$fiftyOne];
    }

    public function testTimeoutRetryReplaysByteIdenticalProductsPayloadWhenStoreProductsChange(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->order['order_full_price'] = '49.00000';
        $fixture->orderProducts = [
            [
                'order_product_id' => '1',
                'product_id' => '10',
                'order_product_name' => 'Canvas "Pro" (v2) \\ Edition €',
                'order_product_quantity' => '2',
                'order_product_price' => '20.00000',
            ],
            [
                'order_product_id' => '2',
                'product_id' => '20',
                'order_product_name' => "Priority 'Support'",
                'order_product_quantity' => '1',
                'order_product_price' => '9.00000',
            ],
        ];
        $fixture->products = [
            ['product_id' => '10', 'product_parent_id' => '0', 'product_description' => "<p>Line 1</p><p>Line 2 'quoted' \\ €</p>"],
        ];

        $transport->queue(function () use ($fixture): never {
            self::assertNotNull($fixture->attempts[1]['products_json']);
            self::assertNull($fixture->attempts[1]['invoice_id']);
            throw new \RuntimeException('fixture timeout');
        });
        $this->assertFailure('fixture timeout', fn () => $payments->start(42, 17));

        // Mutate order lines and product description in store DB before retry.
        $fixture->orderProducts = [[
            'order_product_id' => '1',
            'product_id' => '10',
            'order_product_name' => 'Mutated Product',
            'order_product_quantity' => '9',
            'order_product_price' => '99.00000',
        ]];
        $fixture->products = [
            ['product_id' => '10', 'product_parent_id' => '0', 'product_description' => 'Mutated description'],
        ];

        // Financial change while creating must still fail closed with paymos_attempt_open.
        $fixture->order['order_full_price'] = '50.00000';
        $this->assertFailure('paymos_attempt_open', fn () => $payments->start(42, 17));
        $fixture->order['order_full_price'] = '49.00000';

        $fixture->respond($transport, 'awaiting_client');
        $url = $payments->start(42, 17);
        self::assertSame('https://checkout.paymos.io/invoice/inv_fixture_1', $url);
        self::assertCount(2, $transport->requests);
        self::assertSame($transport->requests[0]['rawBody'], $transport->requests[1]['rawBody']);
        self::assertSame([
            [
                'title' => 'Canvas "Pro" (v2) \\ Edition €',
                'quantity' => 2,
                'unit_amount' => '20',
                'description' => "Line 1\nLine 2 'quoted' \\ €",
            ],
            [
                'title' => "Priority 'Support'",
                'quantity' => 1,
                'unit_amount' => '9',
            ],
        ], $transport->requests[1]['body']['products']);

        // Changing order_full_price replaces the open invoice and picks up current store products for generation 2.
        $fixture->order['order_full_price'] = '99.00000';
        $fixture->respond($transport, 'awaiting_client');
        $transport->queue(PaymentTransportFixture::response(['status' => 'cancelled']));
        $fixture->respond($transport, 'awaiting_client', 2);
        self::assertSame('https://checkout.paymos.io/invoice/inv_fixture_2', $payments->start(42, 17));
        $gen2Products = [[
            'title' => 'Mutated Product',
            'quantity' => 9,
            'unit_amount' => '99',
            'description' => 'Mutated description',
        ]];
        self::assertSame($gen2Products, $transport->requests[4]['body']['products']);

        // Webhook omits order.products while API reverse read may include it; fulfillment still succeeds once.
        $fixture->respond($transport, 'paid', 2, [
            'order' => [
                'external_id' => $fixture->attempts[2]['external_order_id'],
                'amount' => '99',
                'currency' => 'EUR',
                'products' => $gen2Products,
            ],
        ]);
        $paidData = $fixture->invoice('paid', 2);
        unset($paidData['payment_url']);
        $now = time();
        $rawWebhook = json_encode(['event_id' => 'evt_products_paid', 'event_type' => 'invoice.paid',
            'version' => 1, 'occurred_at' => $now, 'data' => $paidData], JSON_THROW_ON_ERROR);
        $sig = 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $rawWebhook, 'whsec_test_fixture');
        self::assertSame(200, $payments->webhook($rawWebhook, $sig, $now));
        self::assertSame('confirmed', $fixture->order['order_status']);
    }

    public function testLegacyImageSnapshotRetryProjectsOnlyTheRemovedKeyWithoutNativeProductReads(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $products = [
            [
                'title' => '  Canvas "Pro" \\ €  ',
                'description' => "Original\nDescription 'quoted' \\ €",
                'image_url' => 'https://legacy.example/original.webp',
                'quantity' => 2,
                'unit_amount' => '12345678901234567890.123456789012345678',
            ],
            ['title' => 'Free Support', 'quantity' => 1, 'unit_amount' => '0.00'],
        ];
        $raw = json_encode($products, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $originalAttempt = [
            'order_id' => 42, 'generation' => 1, 'method_id' => 17,
            'environment' => 'sandbox', 'project_id' => 'prj_fixture', 'external_order_id' => 'hikashop_legacy',
            'amount' => '12.34', 'currency' => 'EUR', 'products_json' => $raw,
            'invoice_id' => null, 'payment_url' => null, 'status' => 'creating', 'review_reason' => null,
        ];
        $fixture->attempts[1] = $originalAttempt;
        $fixture->orderProducts = [[
            'order_product_id' => '1', 'product_id' => '10', 'order_product_name' => 'Mutated Product',
            'order_product_quantity' => '9', 'order_product_price' => '99.00000',
        ]];
        $fixture->products = [['product_id' => '10', 'product_parent_id' => '0', 'product_description' => 'Mutated description']];

        $fixture->order['order_full_price'] = '99.00000';
        $this->assertFailure('paymos_attempt_open', fn () => $payments->start(42, 17));
        $fixture->order['order_full_price'] = '12.34000';
        $fixture->mode = 'live';
        $this->assertFailure('paymos_attempt_open', fn () => $payments->start(42, 17));
        $fixture->mode = 'sandbox';
        self::assertCount(0, $transport->requests);
        self::assertSame($originalAttempt, $fixture->attempts[1]);

        $expected = $products;
        unset($expected[0]['image_url']);
        $transport->queue(function (array $request) use ($fixture, $raw, $expected): never {
            self::assertSame($raw, $fixture->attempts[1]['products_json']);
            self::assertSame($expected, $request['products']);
            self::assertSame('12.34', $request['amount']);
            self::assertSame('EUR', $request['currency']);
            self::assertSame('hikashop_legacy', $request['external_order_id']);
            throw new \RuntimeException('fixture timeout');
        });
        $this->assertFailure('fixture timeout', fn () => $payments->start(42, 17));
        self::assertSame($originalAttempt, $fixture->attempts[1]);

        $fixture->respond($transport, 'awaiting_client');
        self::assertSame('https://checkout.paymos.io/invoice/inv_fixture_1', $payments->start(42, 17));
        self::assertCount(2, $transport->requests);
        self::assertSame($transport->requests[0]['rawBody'], $transport->requests[1]['rawBody']);
        self::assertSame($expected, $transport->requests[1]['body']['products']);
        self::assertSame($raw, $fixture->attempts[1]['products_json']);
        self::assertSame('hikashop_legacy', $fixture->attempts[1]['external_order_id']);
        self::assertCount(1, $fixture->attempts);
        self::assertSame('created', $fixture->order['order_status']);
        self::assertSame([], $fixture->history);
        $queries = implode("\n", $fixture->queries);
        self::assertStringNotContainsString('hikashop_order_product', $queries);
        self::assertStringNotContainsString('hikashop_product', $queries);
        self::assertStringNotContainsString('hikashop_file', $queries);
    }

    public function testExtractSignatureHeaderResolvesServerRedirectAndCaseInsensitiveHeaders(): void
    {
        $sig = 't=1700000000,v1=' . str_repeat('a', 64);
        self::assertSame($sig, Payments::extractSignatureHeader(['HTTP_X_WEBHOOK_SIGNATURE' => " $sig "], []));
        self::assertSame($sig, Payments::extractSignatureHeader([
            'HTTP_X_WEBHOOK_SIGNATURE' => '',
            'REDIRECT_HTTP_X_WEBHOOK_SIGNATURE' => $sig,
        ], []));
        self::assertSame($sig, Payments::extractSignatureHeader([], ['x-webhook-signature' => $sig]));
        self::assertSame($sig, Payments::extractSignatureHeader([], ['X-WEBHOOK-SIGNATURE' => " $sig "]));
        self::assertSame('', Payments::extractSignatureHeader(['HTTP_X_WEBHOOK_SIGNATURE' => '   '], ['Content-Type' => 'application/json']));
    }

    public function testIsMethodReadyAndOrderTotalGuardFailClosed(): void
    {
        [$payments, $fixture] = $this->scenario();
        $fixture->queries = [];
        self::assertTrue($payments->isMethodReady(17));
        $queryCountAfterFirst = count($fixture->queries);
        // Cached per request: second lookup performs zero extra DB queries.
        self::assertTrue($payments->isMethodReady(17));
        self::assertCount($queryCountAfterFirst, $fixture->queries);

        // Disconnected method, unpublished method, and moved-binding method all fail closed.
        self::assertFalse($payments->isMethodReady(0));
        self::assertFalse($payments->isMethodReady(18));

        [$disconnectedPayments, $disconnectedFixture] = $this->scenario();
        $disconnectedFixture->connections = [];
        self::assertFalse($disconnectedPayments->isMethodReady(17));

        [$unpublishedPayments, $unpublishedFixture] = $this->scenario();
        $unpublishedFixture->methods[17]['payment_published'] = 0;
        self::assertFalse($unpublishedPayments->isMethodReady(17));

        [$movedPayments, $movedFixture] = $this->scenario();
        $movedFixture->connections[17]['credentials_envelope'] = 'corrupted-envelope';
        self::assertFalse($movedPayments->isMethodReady(17));

        // Strictly positive order total checks across HikaShop order/cart shapes.
        self::assertTrue(Payments::hasPositiveOrderTotal((object) ['order_full_price' => '12.34000']));
        self::assertTrue(Payments::hasPositiveOrderTotal((object) ['order_full_price' => 12.34]));
        self::assertTrue(Payments::hasPositiveOrderTotal((object) ['full_total' => (object) ['prices' => [(object) ['price_value_with_tax' => 5.5]]]]));
        self::assertTrue(Payments::hasPositiveOrderTotal((object) ['full_total' => (object) ['prices' => [(object) ['price_value' => '1.00']]]]));
        self::assertTrue(Payments::hasPositiveOrderTotal((object) ['cart' => (object) ['full_total' => (object) ['prices' => [(object) ['price_value_with_tax' => 9.99]]]]]));
        self::assertFalse(Payments::hasPositiveOrderTotal((object) ['order_full_price' => '0.00000']));
        self::assertFalse(Payments::hasPositiveOrderTotal((object) ['order_full_price' => 0]));
        self::assertFalse(Payments::hasPositiveOrderTotal((object) ['order_full_price' => '-5.00']));
        self::assertFalse(Payments::hasPositiveOrderTotal((object) ['full_total' => (object) ['prices' => [(object) ['price_value_with_tax' => 0.0]]]]));
        self::assertFalse(Payments::hasPositiveOrderTotal((object) []));
        self::assertFalse(Payments::hasPositiveOrderTotal(null));
    }

    public function testPluginCheckPaymentDisplayAndOnBeforeOrderCreateFailClosed(): void
    {
        $script = <<<'PHP'
declare(strict_types=1);
namespace Joomla\Database {
    interface DatabaseInterface {}
}
namespace Joomla\CMS\Event\Plugin {
    final class AjaxEvent {}
}
namespace Joomla\CMS\Language {
    final class Text
    {
        public static function _(string $key): string { return $key; }
    }
}
namespace Joomla\CMS\Uri {
    final class Uri
    {
        public static function root(): string { return 'https://shop.example/'; }
    }
}
namespace Joomla\CMS {
    final class Factory
    {
        public static object $db;
        public static array $messages = [];
        public static string $liveSite = '';

        public static function getContainer(): object
        {
            return new class {
                public function get(string $id): object { return Factory::$db; }
            };
        }

        public static function getApplication(): object
        {
            return new class {
                public function get(string $key, mixed $default = null): mixed
                {
                    if ($key === 'secret') {
                        return 'plugin-test-secret';
                    }
                    if ($key === 'live_site') {
                        return Factory::$liveSite;
                    }
                    return $default;
                }

                public function enqueueMessage(string $message, string $type): void
                {
                    Factory::$messages[] = [$type, $message];
                }
            };
        }
    }
}
namespace {
    define('_JEXEC', 1);
    $pluginDir = $argv[1];
    $sdkSrc = $argv[2];
    spl_autoload_register(static function (string $class) use ($pluginDir, $sdkSrc): void {
        $map = [
            'PaymosHikaShop\\' => $pluginDir . '/src/',
            'Paymos\\' => $sdkSrc . '/',
        ];
        foreach ($map as $prefix => $base) {
            if (str_starts_with($class, $prefix)) {
                $file = $base . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require_once $file;
                }
                return;
            }
        }
    });

    class hikashopPaymentPlugin
    {
        public static function getSubscribedEvents(): array { return []; }
        public function checkPaymentDisplay(&$method, &$order): bool { return true; }
    }

    // Create a temporary autoload bridge only if vendor/autoload.php is absent in working tree.
    require_once $pluginDir . '/paymos.php';

    $installation = '11111111-2222-4333-8444-555555555555';
    $envs = [];
    foreach (['sandbox' => 'test', 'live' => 'live'] as $e => $p) {
        $envs[$e] = ['api_key' => "pk_{$p}_x", 'api_secret' => "sk_{$p}_x", 'project_id' => 'prj_x', 'webhook_secret' => "whsec_{$p}_x"];
    }
    $envelope17 = \Paymos\Plugin\AesGcmEnvelope::seal(
        ['plugin' => 'hikashop', 'source_url' => 'https://shop.example', 'environments' => $envs],
        "plugin-test-secret\n$installation",
        'paymos-hikashop-v1:17:credentials'
    );

    final class PluginGuardDb implements \Joomla\Database\DatabaseInterface
    {
        public string $sql = '';
        public int $connectionReads = 0;
        public array $connections = [];
        public array $methods = [];
        public string $installation;

        public function __construct(string $installation, string $envelope17)
        {
            $this->installation = $installation;
            $this->methods = [
                17 => ['payment_id' => 17, 'payment_type' => 'paymos', 'payment_published' => 1],
                19 => ['payment_id' => 19, 'payment_type' => 'paymos', 'payment_published' => 1],
            ];
            $this->connections = [
                17 => ['method_id' => 17, 'mode' => 'sandbox', 'credentials_envelope' => $envelope17,
                    'device_user_id' => null, 'device_expires_at' => null, 'device_poll_at' => null],
            ];
        }

        public function quoteName(string $n): string { return "`$n`"; }
        public function quote(string $v): string { return "'$v'"; }
        public function setQuery(string $sql): self { $this->sql = $sql; return $this; }
        public function loadResult(): mixed { return str_contains($this->sql, 'installation_id') ? $this->installation : null; }
        public function loadAssoc(): ?array
        {
            if (preg_match('/hikashop_payment` WHERE payment_id = (\d+)/', $this->sql, $m)) {
                return $this->methods[(int) $m[1]] ?? null;
            }
            if (preg_match('/hikashop_paymos_connection` WHERE method_id = (\d+)/', $this->sql, $m)) {
                ++$this->connectionReads;
                return $this->connections[(int) $m[1]] ?? null;
            }
            return null;
        }
    }

    $db = new PluginGuardDb($installation, $envelope17);
    \Joomla\CMS\Factory::$db = $db;

    $plugin = new \plgHikashoppaymentPaymos();
    // Inject Services cleanly using Reflection so test doesn't require vendor/autoload.php on disk.
    $store = new \PaymosHikaShop\Store($db);
    $connect = new \PaymosHikaShop\ConnectAdmin($store, 'https://shop.example', 'plugin-test-secret');
    $payments = new \PaymosHikaShop\Payments($store, $connect, static function (): void {});
    $ref = new \ReflectionClass($plugin);
    foreach (['connect' => $connect, 'payments' => $payments] as $prop => $val) {
        $p = $ref->getProperty($prop);
        $p->setValue($plugin, $val);
    }

    $connectedMethod = (object) ['payment_id' => 17, 'payment_type' => 'paymos'];
    $disconnectedMethod = (object) ['payment_id' => 19, 'payment_type' => 'paymos'];
    $positiveCart = (object) ['full_total' => (object) ['prices' => [(object) ['price_value_with_tax' => 25.0]]]];
    $zeroCart = (object) ['full_total' => (object) ['prices' => [(object) ['price_value_with_tax' => 0.0]]]];

    $displayConnected = $plugin->checkPaymentDisplay($connectedMethod, $positiveCart);
    $readsAfterFirst = $db->connectionReads;
    $displayConnectedCached = $plugin->checkPaymentDisplay($connectedMethod, $positiveCart);
    $readsAfterSecond = $db->connectionReads;
    $displayDisconnected = $plugin->checkPaymentDisplay($disconnectedMethod, $positiveCart);
    $displayZero = $plugin->checkPaymentDisplay($connectedMethod, $zeroCart);

    $otherOrder = (object) ['order_payment_method' => 'paypal', 'order_payment_id' => 99, 'order_full_price' => '0.00000'];
    $doOther = true;
    $plugin->onBeforeOrderCreate($otherOrder, $doOther);

    $badPaymosOrder = (object) ['order_payment_method' => 'paymos', 'order_payment_id' => 19, 'order_full_price' => '15.00000'];
    $doBadPaymos = true;
    $plugin->onBeforeOrderCreate($badPaymosOrder, $doBadPaymos);

    $zeroPaymosOrder = (object) ['order_payment_method' => 'paymos', 'order_payment_id' => 17, 'order_full_price' => '0.00000'];
    $doZeroPaymos = true;
    $plugin->onBeforeOrderCreate($zeroPaymosOrder, $doZeroPaymos);

    $goodPaymosOrder = (object) ['order_payment_method' => 'paymos', 'order_payment_id' => 17, 'order_full_price' => '15.00000'];
    $doGoodPaymos = true;
    $plugin->onBeforeOrderCreate($goodPaymosOrder, $doGoodPaymos);

    echo json_encode([
        'displayConnected' => $displayConnected,
        'displayConnectedCached' => $displayConnectedCached,
        'readsAfterFirst' => $readsAfterFirst,
        'readsAfterSecond' => $readsAfterSecond,
        'displayDisconnected' => $displayDisconnected,
        'displayZero' => $displayZero,
        'doOther' => $doOther,
        'doBadPaymos' => $doBadPaymos,
        'doZeroPaymos' => $doZeroPaymos,
        'doGoodPaymos' => $doGoodPaymos,
        'messagesCount' => count(\Joomla\CMS\Factory::$messages),
    ], JSON_THROW_ON_ERROR);
}
PHP;
        $cmd = [PHP_BINARY];
        $ini = php_ini_loaded_file();
        if (is_string($ini) && $ini !== '') {
            $cmd[] = '-c';
            $cmd[] = $ini;
        }
        $sdkSrc = is_dir(dirname(__DIR__) . '/vendor/paymos/php-sdk/src')
            ? dirname(__DIR__) . '/vendor/paymos/php-sdk/src'
            : dirname(__DIR__, 2) . '/php-sdk/src';
        $cmd = array_merge($cmd, [
            '-d', 'display_errors=stderr', '-r', $script,
            dirname(__DIR__), $sdkSrc,
        ]);
        $process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), (string) $errors);

        $data = json_decode((string) $output, true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($data['displayConnected']);
        self::assertTrue($data['displayConnectedCached']);
        self::assertSame($data['readsAfterFirst'], $data['readsAfterSecond']);
        self::assertFalse($data['displayDisconnected']);
        self::assertFalse($data['displayZero']);
        self::assertTrue($data['doOther']);
        self::assertFalse($data['doBadPaymos']);
        self::assertFalse($data['doZeroPaymos']);
        self::assertTrue($data['doGoodPaymos']);
        self::assertSame(2, $data['messagesCount']);
    }

    #[TestWith([400, 'currency_not_supported'])]
    #[TestWith([401, 'unauthorized'])]
    #[TestWith([403, 'forbidden'])]
    #[TestWith([404, 'project_not_found'])]
    #[TestWith([422, 'unprocessable_entity'])]
    public function testDefinitivePreCreation4xxMarksNewGenerationRejectedSoOrderIsNotBricked(int $status, string $code): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $transport->queue(new HttpResponse($status, json_encode([
            'type' => 'https://paymos.io/docs/errors/codes#' . $code,
            'title' => 'Error', 'status' => $status, 'detail' => 'Rejected before create.', 'code' => $code,
        ], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/problem+json']));

        try {
            $payments->start(42, 17);
            self::fail('Expected API rejection.');
        } catch (\Paymos\Exception\ApiException $error) {
            self::assertSame($status, $error->statusCode());
        }

        self::assertSame('rejected', $fixture->attempts[1]['status']);
        self::assertNull($fixture->attempts[1]['invoice_id']);

        // Updating the order opens generation 2 cleanly instead of bricking in 'creating'.
        $fixture->order['order_full_price'] = '15.00000';
        $fixture->respond($transport, 'awaiting_client', 2);
        self::assertSame('https://checkout.paymos.io/invoice/inv_fixture_2', $payments->start(42, 17));
        self::assertCount(2, $fixture->attempts);
    }

    public function testConflict409AndRetryAfterTimeoutKeepAttemptUnresolvedInCreating(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $transport->queue(new HttpResponse(409, json_encode([
            'type' => 'https://paymos.io/docs/errors/codes#idempotency_conflict',
            'title' => 'Conflict', 'status' => 409, 'detail' => 'Conflict.', 'code' => 'idempotency_conflict',
        ], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/problem+json']));

        try {
            $payments->start(42, 17);
            self::fail('Expected 409 conflict.');
        } catch (\Paymos\Exception\ApiException $error) {
            self::assertSame(409, $error->statusCode());
        }
        self::assertSame('creating', $fixture->attempts[1]['status']);
        $fixture->order['order_full_price'] = '15.00000';
        $this->assertFailure('paymos_attempt_open', fn () => $payments->start(42, 17));

        // A 401 on a retried generation after an earlier timeout must NOT mark the earlier attempt rejected.
        [$retryPayments, $retryFixture, $retryTransport] = $this->scenario();
        $retryTransport->queue(static function (): never {
            throw new \RuntimeException('fixture timeout');
        });
        $this->assertFailure('fixture timeout', fn () => $retryPayments->start(42, 17));
        $retryTransport->queue(new HttpResponse(401, json_encode([
            'type' => 'https://paymos.io/docs/errors/codes#unauthorized',
            'title' => 'Unauthorized', 'status' => 401, 'detail' => 'Bad key.', 'code' => 'unauthorized',
        ], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/problem+json']));
        try {
            $retryPayments->start(42, 17);
            self::fail('Expected 401 on retry.');
        } catch (\Paymos\Exception\ApiException $error) {
            self::assertSame(401, $error->statusCode());
        }
        self::assertSame('creating', $retryFixture->attempts[1]['status']);
    }

    public function testUnauthenticatedWebhookReturnsUniform401WithoutInvoiceOrConnectionOracle(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);

        $now = time();
        $badSig = 't=' . $now . ',v1=' . str_repeat('0', 64);

        // 1. Unknown invoice ID with invalid signature -> 401 (NOT 404).
        $unknownRaw = json_encode([
            'event_id' => 'evt_unknown', 'event_type' => 'invoice.paid', 'version' => 1, 'occurred_at' => $now,
            'data' => ['invoice_id' => 'inv_does_not_exist', 'project_id' => 'prj_fixture', 'is_test' => true],
        ], JSON_THROW_ON_ERROR);
        self::assertSame(401, $payments->webhook($unknownRaw, $badSig, $now));

        // 2. Existing invoice ID on connected method with invalid signature -> 401.
        [$existingRaw] = $this->event($fixture, 'evt_existing_bad', 'paid');
        self::assertSame(401, $payments->webhook($existingRaw, $badSig, $now));

        // 3. Malformed JSON with invalid signature -> 401.
        self::assertSame(401, $payments->webhook('{not-json', $badSig, $now));

        // 4. Existing invoice ID when method is disconnected -> 401 (NOT 503).
        $savedConnections = $fixture->connections;
        $fixture->connections = [];
        self::assertSame(401, $payments->webhook($existingRaw, $badSig, $now));
        self::assertSame(401, $payments->webhook($unknownRaw, $badSig, $now));

        // 5. Broken/moved credentials envelope -> 401 (NOT 503).
        $fixture->connections = [17 => [
            'method_id' => 17, 'mode' => 'sandbox', 'credentials_envelope' => 'corrupted',
            'device_user_id' => null, 'device_expires_at' => null, 'device_poll_at' => null,
        ]];
        self::assertSame(401, $payments->webhook($existingRaw, $badSig, $now));

        // 6. Authenticated request for an unknown/foreign invoice ID -> 200 + dedup commit (0 API calls, no 404 storm).
        $fixture->connections = $savedConnections;
        $validUnknownSig = 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $unknownRaw, 'whsec_test_fixture');
        $apiCountBefore = count($transport->requests);
        self::assertSame(200, $payments->webhook($unknownRaw, $validUnknownSig, $now));
        self::assertSame(1, $fixture->events['evt_unknown']['committed']);
        self::assertCount($apiCountBefore, $transport->requests);
        self::assertSame(200, $payments->webhook($unknownRaw, $validUnknownSig, $now));

        // 7. Second connected method with distinct webhook secret cannot authenticate method 17's invoice -> 401.
        $otherEnvs = [];
        foreach (['sandbox' => 'other_test', 'live' => 'other_live'] as $env => $prefix) {
            $otherEnvs[$env] = [
                'api_key' => "pk_{$prefix}_fixture", 'api_secret' => "sk_{$prefix}_fixture",
                'project_id' => 'prj_other', 'webhook_secret' => "whsec_{$prefix}_fixture",
            ];
        }
        $fixture->connections[19] = [
            'method_id' => 19, 'mode' => 'sandbox',
            'credentials_envelope' => AesGcmEnvelope::seal(
                ['plugin' => 'hikashop', 'source_url' => PaymentDatabaseFixture::SITE, 'environments' => $otherEnvs],
                PaymentDatabaseFixture::SECRET . "\n11111111-2222-4333-8444-555555555555",
                'paymos-hikashop-v1:19:credentials'
            ),
            'device_user_id' => null, 'device_expires_at' => null, 'device_poll_at' => null,
        ];
        $crossMethodSig = 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $existingRaw, 'whsec_other_test_fixture');
        self::assertSame(401, $payments->webhook($existingRaw, $crossMethodSig, $now));
    }

    public function testManualReconcileRecoversNullInvoiceIdViaListPage(): void
    {
        // Case A: listPage returns unique exact paid invoice with payment_url -> binds and projects in 1 call.
        [$payments, $fixture, $transport] = $this->scenario();
        $transport->queue(static function (): never {
            throw new \RuntimeException('fixture timeout');
        });
        $this->assertFailure('fixture timeout', fn () => $payments->start(42, 17));
        self::assertNull($fixture->attempts[1]['invoice_id']);

        $transport->queue(PaymentTransportFixture::response([
            'items' => [$fixture->invoice('paid', 1)],
            'next_cursor' => null,
        ]));
        self::assertSame('paid', $payments->reconcile(42, 17));
        self::assertSame('inv_fixture_1', $fixture->attempts[1]['invoice_id']);
        self::assertSame('confirmed', $fixture->order['order_status']);
        self::assertCount(1, $fixture->effects);
        self::assertSame(
            'external_order_id=' . $fixture->attempts[1]['external_order_id'] . '&limit=2',
            $transport->requests[1]['query']
        );

        // Case B: listPage omits payment_url -> falls back to GET /v1/invoices/{id}, binds and projects.
        [$fallbackPayments, $fallbackFixture, $fallbackTransport] = $this->scenario();
        $fallbackTransport->queue(static function (): never {
            throw new \RuntimeException('fixture timeout');
        });
        $this->assertFailure('fixture timeout', fn () => $fallbackPayments->start(42, 17));
        $summaryInvoice = $fallbackFixture->invoice('paid', 1);
        unset($summaryInvoice['payment_url']);
        $fallbackTransport->queue(PaymentTransportFixture::response(['items' => [$summaryInvoice], 'next_cursor' => null]));
        $fallbackFixture->respond($fallbackTransport, 'paid', 1);
        self::assertSame('paid', $fallbackPayments->reconcile(42, 17));
        self::assertSame('inv_fixture_1', $fallbackFixture->attempts[1]['invoice_id']);
        self::assertSame('confirmed', $fallbackFixture->order['order_status']);

        // Case C: listPage returns 0 items or 2 items -> stays in 'review' with invoice_id NULL.
        [$emptyPayments, $emptyFixture, $emptyTransport] = $this->scenario();
        $emptyTransport->queue(static function (): never {
            throw new \RuntimeException('fixture timeout');
        });
        $this->assertFailure('fixture timeout', fn () => $emptyPayments->start(42, 17));
        $emptyTransport->queue(PaymentTransportFixture::response(['items' => [], 'next_cursor' => null]));
        self::assertSame('review', $emptyPayments->reconcile(42, 17));
        self::assertNull($emptyFixture->attempts[1]['invoice_id']);

        $emptyTransport->queue(PaymentTransportFixture::response([
            'items' => [$emptyFixture->invoice('paid', 1), array_replace($emptyFixture->invoice('paid', 1), ['invoice_id' => 'inv_fixture_dup'])],
            'next_cursor' => null,
        ]));
        self::assertSame('review', $emptyPayments->reconcile(42, 17));
        self::assertNull($emptyFixture->attempts[1]['invoice_id']);

        // Case D: listPage returns mismatched project_id -> throws paymos_invoice_binding_conflict.
        $emptyTransport->queue(PaymentTransportFixture::response([
            'items' => [array_replace($emptyFixture->invoice('paid', 1), ['project_id' => 'prj_other'])],
            'next_cursor' => null,
        ]));
        $this->assertFailure('paymos_invoice_binding_conflict', fn () => $emptyPayments->reconcile(42, 17));
    }

    public function testPaymosEndTemplateUsesDomContentLoadedWithoutHikashopReady(): void
    {
        $script = <<<'PHP'
declare(strict_types=1);
namespace Joomla\CMS\Language {
    final class Text
    {
        public static function _(string $key): string { return $key; }
    }
}
namespace Joomla\CMS {
    final class Factory
    {
        public static array $inlineScripts = [];

        public static function getApplication(): object
        {
            return new class {
                public function getDocument(): object
                {
                    return new class {
                        public function getWebAssetManager(): object
                        {
                            return new class {
                                public function addInlineScript(string $js): void
                                {
                                    Factory::$inlineScripts[] = $js;
                                }
                            };
                        }
                    };
                }
            };
        }
    }
}
namespace {
    define('_JEXEC', 1);
    require_once $argv[1] . '/src/Payments.php';
    $template = $argv[1] . '/paymos_end.php';
    $host = new class {
        public ?string $paymosPaymentUrl = 'https://checkout.paymos.io/invoice/inv_test_123';
        public function render(string $file): string
        {
            ob_start();
            require $file;
            return (string) ob_get_clean();
        }
    };
    $html = $host->render($template);
    echo json_encode(['html' => $html, 'scripts' => \Joomla\CMS\Factory::$inlineScripts], JSON_THROW_ON_ERROR);
}
PHP;
        $cmd = [PHP_BINARY];
        $ini = php_ini_loaded_file();
        if (is_string($ini) && $ini !== '') {
            $cmd[] = '-c';
            $cmd[] = $ini;
        }
        $cmd = array_merge($cmd, ['-d', 'display_errors=stderr', '-r', $script, dirname(__DIR__)]);
        $process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), (string) $errors);

        $data = json_decode((string) $output, true, 512, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('href="https://checkout.paymos.io/invoice/inv_test_123"', $data['html']);
        self::assertCount(1, $data['scripts']);
        self::assertStringNotContainsString('window.hikashop', $data['scripts'][0]);
        self::assertStringNotContainsString('hikashop.ready', $data['scripts'][0]);
        self::assertStringContainsString('DOMContentLoaded', $data['scripts'][0]);
        self::assertStringContainsString('document.readyState', $data['scripts'][0]);
    }

    public function testCustomCreatedAndConfirmedOrderStatusesFromHikashopConfig(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->configRows = [
            ['config_namekey' => 'order_created_status', 'config_value' => 'pending_custom'],
            ['config_namekey' => 'order_confirmed_status', 'config_value' => 'paid_custom'],
        ];
        $fixture->order['order_status'] = 'pending_custom';

        $fixture->respond($transport, 'awaiting_client');
        self::assertSame('https://checkout.paymos.io/invoice/inv_fixture_1', $payments->start(42, 17));

        $fixture->respond($transport, 'paid');
        self::assertSame(200, $payments->webhook(...$this->event($fixture, 'evt_custom_paid', 'paid')));
        self::assertSame('paid_custom', $fixture->order['order_status']);
        self::assertCount(1, $fixture->effects);

        // Replay remains idempotent with custom confirmed status.
        $fixture->respond($transport, 'paid');
        self::assertSame(200, $payments->webhook(...$this->event($fixture, 'evt_custom_paid_replay', 'paid')));
        self::assertSame('paid_custom', $fixture->order['order_status']);
        self::assertSame(1, $fixture->projections);
    }

    public function testSandboxPaidWebhookAndReconcileAreBlockedWhenMethodSwitchedToLive(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        self::assertSame('sandbox', $fixture->attempts[1]['environment']);

        // Switch the owning payment method from sandbox to live.
        $fixture->mode = 'live';

        // Signed sandbox paid webhook must route to review, exit non-5xx (200), and NEVER confirm the order.
        $fixture->respond($transport, 'paid');
        $event = $this->event($fixture, 'evt_sbx_in_live', 'paid');
        self::assertSame(200, $payments->webhook(...$event));
        self::assertSame('created', $fixture->order['order_status']);
        self::assertSame(0, $fixture->projections);
        self::assertSame([], $fixture->effects);
        self::assertSame([], $fixture->history);
        self::assertSame('paymos_environment_mismatch', $fixture->attempts[1]['review_reason']);
        self::assertSame(1, $fixture->events['evt_sbx_in_live']['committed']);

        // Admin reconcile must also hold in review without calling modifyOrder(..., 'confirmed').
        $fixture->respond($transport, 'paid');
        self::assertSame('review', $payments->reconcile(42, 17));
        self::assertSame('created', $fixture->order['order_status']);
        self::assertSame(0, $fixture->projections);
        self::assertSame('paymos_environment_mismatch', $fixture->attempts[1]['review_reason']);

        // Checkout start must not bypass the review hold.
        $this->assertFailure('paymos_payment_needs_review', fn () => $payments->start(42, 17));
    }

    public function testLivePaidWebhookAndReconcileAreHeldWhenMethodSwitchedToSandbox(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->mode = 'live';
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);
        self::assertSame('live', $fixture->attempts[1]['environment']);

        // Temporarily switch the owning payment method to sandbox.
        $fixture->mode = 'sandbox';

        $fixture->respond($transport, 'paid');
        $event = $this->event($fixture, 'evt_live_in_sbx', 'paid', [], 'live');
        self::assertSame(200, $payments->webhook(...$event));
        self::assertSame('created', $fixture->order['order_status']);
        self::assertSame(0, $fixture->projections);
        self::assertSame([], $fixture->effects);
        self::assertSame('paymos_environment_mismatch', $fixture->attempts[1]['review_reason']);
        self::assertSame(1, $fixture->events['evt_live_in_sbx']['committed']);

        $fixture->respond($transport, 'paid');
        self::assertSame('review', $payments->reconcile(42, 17));
        self::assertSame('created', $fixture->order['order_status']);
        self::assertSame(0, $fixture->projections);
        self::assertSame('paymos_environment_mismatch', $fixture->attempts[1]['review_reason']);
    }

    public function testWebhookAndReconcileRejectNullOrMissingIsTestFailClosed(): void
    {
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->respond($transport, 'awaiting_client');
        $payments->start(42, 17);

        // Null is_test webhook -> rejected fail-closed with 400.
        self::assertSame(400, $payments->webhook(...$this->event($fixture, 'evt_null_is_test', 'paid', ['is_test' => null])));

        // Missing is_test webhook -> rejected fail-closed with 400.
        $now = time();
        $data = $fixture->invoice('paid');
        unset($data['payment_url'], $data['is_test']);
        $rawMissing = json_encode([
            'event_id' => 'evt_missing_is_test', 'event_type' => 'invoice.paid',
            'version' => 1, 'occurred_at' => $now, 'data' => $data,
        ], JSON_THROW_ON_ERROR);
        $sigMissing = 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $rawMissing, 'whsec_test_fixture');
        self::assertSame(400, $payments->webhook($rawMissing, $sigMissing, $now));

        // API invoice response with null is_test in reconcile -> binding conflict, zero projections.
        $fixture->respond($transport, 'paid', 1, ['is_test' => null]);
        $this->assertFailure('paymos_invoice_binding_conflict', fn () => $payments->reconcile(42, 17));
        self::assertSame('created', $fixture->order['order_status']);
        self::assertSame(0, $fixture->projections);
    }

    public function testPriorSandboxPaidAndPaidLateWebhooksNeverPoisonLiveCurrentAttempt(): void
    {
        // A10-05: Sandbox Gen 1 late/paid webhooks must NOT write PRIOR_PAYMENT_REVIEW onto LIVE Gen 2.
        foreach (['paid_late', 'paid'] as $scenario) {
            [$payments, $fixture, $transport] = $this->scenario();
            $fixture->respond($transport, 'awaiting_client', 1);
            $payments->start(42, 17);
            self::assertSame('sandbox', $fixture->attempts[1]['environment']);

            // Switch method to live and replace Gen 1 with LIVE Gen 2.
            $fixture->mode = 'live';
            $fixture->respond($transport, 'expired', 1);
            $fixture->respond($transport, 'awaiting_client', 2);
            $payments->start(42, 17);
            self::assertSame('live', $fixture->attempts[2]['environment']);
            self::assertNull($fixture->attempts[2]['review_reason']);

            if ($scenario === 'paid_late') {
                $fixture->respond($transport, 'expired', 1, ['paid_late_at' => time()]);
                $event = $this->event($fixture, 'evt_sbx_gen1_late', 'expired', [], 'sandbox', 'invoice.paid_late');
            } else {
                $fixture->respond($transport, 'paid', 1);
                $event = $this->event($fixture, 'evt_sbx_gen1_paid', 'paid', [], 'sandbox', 'invoice.paid');
            }

            self::assertSame(200, $payments->webhook(...$event));
            self::assertSame('paymos_environment_mismatch', $fixture->attempts[1]['review_reason']);
            self::assertNull($fixture->attempts[2]['review_reason'], "Scenario $scenario must not poison LIVE Gen 2.");
            self::assertSame('awaiting_client', $fixture->attempts[2]['status']);
            self::assertSame('created', $fixture->order['order_status']);
            self::assertSame(0, $fixture->projections);

            // LIVE Gen 2 remains payable and settles normally on its live webhook.
            $fixture->respond($transport, 'paid', 2);
            $liveData = $fixture->invoice('paid', 2);
            unset($liveData['payment_url']);
            $now = time();
            $liveRaw = json_encode([
                'event_id' => 'evt_live_gen2_paid_' . $scenario,
                'event_type' => 'invoice.paid',
                'version' => 1,
                'occurred_at' => $now,
                'data' => $liveData,
            ], JSON_THROW_ON_ERROR);
            $liveSig = 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $liveRaw, 'whsec_live_fixture');
            self::assertSame(200, $payments->webhook($liveRaw, $liveSig, $now));
            self::assertSame('confirmed', $fixture->order['order_status']);
            self::assertNull($fixture->attempts[2]['review_reason']);
        }

        // Even if active mode is toggled back to sandbox while Gen 2 is LIVE, Gen 1 sandbox paid_late
        // must still NOT mutate LIVE Gen 2 because $current['environment'] !== $attempt['environment'].
        [$payments, $fixture, $transport] = $this->scenario();
        $fixture->respond($transport, 'awaiting_client', 1);
        $payments->start(42, 17);
        $fixture->mode = 'live';
        $fixture->respond($transport, 'expired', 1);
        $fixture->respond($transport, 'awaiting_client', 2);
        $payments->start(42, 17);
        $fixture->mode = 'sandbox';

        $fixture->respond($transport, 'expired', 1, ['paid_late_at' => time()]);
        self::assertSame(200, $payments->webhook(...$this->event($fixture, 'evt_sbx_gen1_late_toggled', 'expired', [], 'sandbox', 'invoice.paid_late')));
        self::assertSame('paymos_paid_late', $fixture->attempts[1]['review_reason']);
        self::assertNull($fixture->attempts[2]['review_reason']);
    }

    public function testR10A405NonTransient4xxForeignInvoiceAndTransient503(): void
    {
        // 1. Non-transient 4xx (400, 401, 403, 404, 410, 422) on reverse verify -> HTTP 200 + manual review + dedup commit.
        foreach ([400, 401, 403, 404, 410, 422] as $code) {
            [$payments, $fixture, $transport] = $this->scenario();
            $fixture->respond($transport, 'awaiting_client');
            $payments->start(42, 17);
            $transport->queue(new HttpResponse($code, json_encode([
                'type' => 'https://paymos.io/docs/errors/codes#not_found',
                'title' => 'Client Error',
                'status' => $code,
                'detail' => 'Permanent error ' . $code,
                'code' => 'not_found',
            ], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/problem+json']));

            $ev = $this->event($fixture, 'evt_4xx_' . $code, 'paid');
            self::assertSame(200, $payments->webhook(...$ev), "Non-transient HTTP {$code} must return 200.");
            self::assertSame(1, $fixture->events['evt_4xx_' . $code]['committed'] ?? 0);
            self::assertSame('paymos_reverse_verification_failed', $fixture->attempts[1]['review_reason']);
            self::assertSame(0, $fixture->projections);
            self::assertSame('created', $fixture->order['order_status']);

            // Replay deduplicates without issuing another API call.
            self::assertSame(200, $payments->webhook(...$ev));
            self::assertCount(2, $transport->requests);
        }

        // 2. Transient 408 / 429 / 503 and transport exceptions preserve HTTP 503 + release dedup so retry settles.
        foreach ([408, 429, 503] as $transientCode) {
            [$payments, $fixture, $transport] = $this->scenario();
            $fixture->respond($transport, 'awaiting_client');
            $payments->start(42, 17);
            $transport->queue(new HttpResponse($transientCode, '{}', ['Retry-After' => '0']));

            $ev = $this->event($fixture, 'evt_transient_' . $transientCode, 'paid');
            self::assertSame(503, $payments->webhook(...$ev), "Transient HTTP {$transientCode} must return 503.");
            self::assertArrayNotHasKey('evt_transient_' . $transientCode, $fixture->events);
            self::assertNull($fixture->attempts[1]['review_reason']);

            // Retry after upstream recovers succeeds.
            $fixture->respond($transport, 'paid');
            self::assertSame(200, $payments->webhook(...$ev));
            self::assertSame('confirmed', $fixture->order['order_status']);
        }

        // 3. Transport timeout exception preserves HTTP 503.
        [$paymentsNet, $fixtureNet, $transportNet] = $this->scenario();
        $fixtureNet->respond($transportNet, 'awaiting_client');
        $paymentsNet->start(42, 17);
        $transportNet->queue(static function (): never {
            throw new \RuntimeException('Paymos HTTP error: timed out');
        });
        $netEv = $this->event($fixtureNet, 'evt_net_timeout', 'paid');
        self::assertSame(503, $paymentsNet->webhook(...$netEv));
        self::assertArrayNotHasKey('evt_net_timeout', $fixtureNet->events);

        // 4. Foreign-project invoice.* with valid signature -> HTTP 200 + dedup commit + 0 API calls.
        [$paymentsForeign, $fixtureForeign, $transportForeign] = $this->scenario();
        $now = time();
        $foreignRaw = json_encode([
            'event_id' => 'evt_foreign_proj_inv',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => $now,
            'data' => [
                'invoice_id' => 'inv_foreign_proj_1',
                'project_id' => 'prj_other_store',
                'is_test' => true,
                'status' => 'paid',
                'order' => ['external_id' => 'wc_order_55', 'amount' => '20', 'currency' => 'EUR'],
            ],
        ], JSON_THROW_ON_ERROR);
        $foreignSig = 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $foreignRaw, 'whsec_test_fixture');
        self::assertSame(200, $paymentsForeign->webhook($foreignRaw, $foreignSig, $now));
        self::assertSame(1, $fixtureForeign->events['evt_foreign_proj_inv']['committed'] ?? 0);
        self::assertCount(0, $transportForeign->requests);
    }

    private static function minorUnitError(): HttpResponse
    {
        return new HttpResponse(400, json_encode([
            'type' => 'https://paymos.io/docs/errors/codes#amount_too_many_decimals',
            'status' => 400, 'title' => 'Bad Request', 'detail' => 'Invalid amount precision.',
            'code' => 'amount_too_many_decimals', 'field' => 'amount',
        ], JSON_THROW_ON_ERROR), []);
    }

    private function assertFailure(string $message, callable $call): void
    {
        try {
            $call();
        } catch (\RuntimeException $error) {
            self::assertSame($message, $error->getMessage());
            return;
        }
        self::fail('Expected payment to refuse: ' . $message);
    }

    private function event(
        PaymentDatabaseFixture $fixture,
        string $eventId,
        string $status,
        array $override = [],
        string $signWith = 'sandbox',
        ?string $type = null
    ): array {
        $now = time();
        $data = array_replace($fixture->invoice($status), $override);
        unset($data['payment_url']);
        $raw = json_encode(['event_id' => $eventId, 'event_type' => $type ?? 'invoice.' . $status,
            'version' => 1, 'occurred_at' => $now, 'data' => $data], JSON_THROW_ON_ERROR);
        $secret = $signWith === 'live' ? 'whsec_live_fixture' : 'whsec_test_fixture';
        return [$raw, 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $raw, $secret), $now];
    }

    private function unboundOverpaymentEvent(PaymentDatabaseFixture $fixture): array
    {
        return $this->event($fixture, 'evt_unbound_overpayment', 'created', [
            'withdrawal_id' => 'wdr_OutsideFixture', 'external_order_id' => 'outside-refund',
            'type' => 'refund', 'mode' => 'overpayment', 'is_final' => false,
        ], 'sandbox', 'withdrawal.created');
    }

    private function scenario(?callable $onWithdrawal = null, bool $refundContract = false, bool $wireRefundAdapter = false): array
    {
        $fixture = new PaymentDatabaseFixture($refundContract);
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
        $db->method('loadResult')->willReturnCallback($fixture->query(...));
        $db->method('loadAssoc')->willReturnCallback($fixture->query(...));
        $db->method('loadAssocList')->willReturnCallback($fixture->query(...));
        $db->method('execute')->willReturnCallback($fixture->query(...));
        $db->method('getAffectedRows')->willReturnCallback(static fn () => $fixture->affected);

        $transport = new PaymentTransportFixture();
        $store = new Store($db);
        $admin = new ConnectAdmin($store, PaymentDatabaseFixture::SITE, PaymentDatabaseFixture::SECRET);
        if ($wireRefundAdapter) {
            $refunds = new RefundAdapter($store, $admin, static fn (): never => throw new \LogicException('Unexpected native refund'));
            $onWithdrawal = $refunds->callback(...);
        }
        $payments = new Payments($store, $admin, $fixture->project(...), $onWithdrawal,
            static fn (array $keys) => new Client(new ClientConfig($keys['api_key'], $keys['api_secret']), $transport));
        return [$payments, $fixture, $transport, $store];
    }
}

/** Keeps the SDK signing/request/response stack real while controlling the API answers. */
final class PaymentTransportFixture implements TransportInterface
{
    public array $requests = [];
    private array $responses = [];

    public static function response(array $data): HttpResponse
    {
        return new HttpResponse(200, json_encode($data, JSON_THROW_ON_ERROR), []);
    }

    public function queue(HttpResponse|callable $response): void
    {
        $this->responses[] = $response;
    }

    public function request($method, $url, array $headers, $body, $timeoutSeconds): HttpResponse
    {
        $decoded = $body === null || $body === '' ? null : json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        preg_match('~\AHMAC-SHA256 ([^:]+):[a-zA-Z0-9+/]+={0,2}\z~', $headers['Authorization'] ?? '', $authorization);
        $this->requests[] = ['method' => $method, 'path' => parse_url($url, PHP_URL_PATH), 'query' => parse_url($url, PHP_URL_QUERY),
            'key' => $authorization[1] ?? null, 'body' => $decoded, 'rawBody' => $body];
        $response = array_shift($this->responses);
        if ($response === null) {
            throw new \LogicException('Unplanned request to the mock Paymos API');
        }
        return $response instanceof HttpResponse ? $response : $response($decoded);
    }
}

/** Transactional SQL seam. All reads/writes go through the real Store and EventStore. */
final class PaymentDatabaseFixture
{
    public const SITE = 'https://shop.example';
    public const SECRET = 'payment-fixture-secret';
    private const INSTALLATION = '11111111-2222-4333-8444-555555555555';

    public readonly object $connection;
    public mixed $monitor = null;
    public string $sql = '';
    public string $mode = 'sandbox';
    public int $affected = 0;
    public int $projections = 0;
    public bool $failNextEventCommit = false;
    public bool $omitHistory = false;
    public ?array $transaction = null;
    public array $attempts = [];
    public array $events = [];
    public array $history = [];
    public array $effects = [];
    public array $orderProducts = [];
    public array $products = [];
    public array $queries = [];
    public array $configRows = [];
    public array $connections = [];
    public array $methods = [
        17 => ['payment_id' => 17, 'payment_type' => 'paymos', 'payment_published' => 1],
    ];
    public array $order = [
        'order_id' => 42, 'order_payment_id' => '17', 'order_payment_method' => 'paymos',
        'order_status' => 'created', 'order_full_price' => '12.34000', 'order_currency_id' => 1,
    ];
    private string $credentialEnvelope;

    public function __construct(bool $refundContract = false)
    {
        $this->connection = new \stdClass();
        $environments = [];
        foreach (['sandbox' => 'test', 'live' => 'live'] as $environment => $prefix) {
            $environments[$environment] = ['api_key' => "pk_{$prefix}_fixture", 'api_secret' => "sk_{$prefix}_fixture",
                'project_id' => 'prj_fixture', 'webhook_secret' => "whsec_{$prefix}_fixture"];
        }
        if ($refundContract) {
            $environments['sandbox'] += ['capabilities' => ['invoice_refunds_v1'], 'refund_contract_version' => 1, 'refunds_enabled' => false];
        }
        $this->credentialEnvelope = AesGcmEnvelope::seal([
            'plugin' => 'hikashop', 'source_url' => self::SITE, 'environments' => $environments,
        ], self::SECRET . "\n" . self::INSTALLATION, 'paymos-hikashop-v1:17:credentials');
        $this->connections[17] = [
            'method_id' => 17, 'mode' => $this->mode, 'credentials_envelope' => $this->credentialEnvelope,
            'device_user_id' => null, 'device_expires_at' => null, 'device_poll_at' => null,
        ];
    }

    public function project(int $orderId, string $marker, string $status = 'confirmed'): void
    {
        TestCase::assertSame(42, $orderId);
        TestCase::assertNotNull($this->transaction);
        ++$this->projections;
        $this->order['order_status'] = $status;
        if (!$this->omitHistory) {
            $this->history[] = ['status' => $status, 'marker' => $marker];
        }
    }

    public function respond(PaymentTransportFixture $transport, string $status, int $generation = 1, array $override = []): void
    {
        $transport->queue(fn () => PaymentTransportFixture::response(array_replace($this->invoice($status, $generation), $override)));
    }

    public function respondRefunds(PaymentTransportFixture $transport, array $items): void
    {
        $transport->queue(function () use ($items): HttpResponse {
            TestCase::assertNull($this->transaction);
            TestCase::assertNotNull($this->monitor);
            return PaymentTransportFixture::response(['items' => $items, 'next_cursor' => null]);
        });
    }

    public static function refund(string $mode): array
    {
        return [
            'withdrawal_id' => 'wdr_Fixture' . ucfirst($mode), 'invoice_id' => 'inv_fixture_1', 'project_id' => 'prj_fixture',
            'type' => 'refund', 'mode' => $mode, 'status' => 'completed', 'is_final' => true, 'is_test' => true,
            'external_order_id' => 'refund-fixture-' . $mode,
        ];
    }

    public function invoice(string $status, int $generation = 1): array
    {
        $row = $this->attempts[$generation];
        return [
            'invoice_id' => 'inv_fixture_' . $generation, 'project_id' => $row['project_id'],
            'status' => $status, 'is_test' => $row['environment'] === 'sandbox',
            'payment_url' => 'https://checkout.paymos.io/invoice/inv_fixture_' . $generation,
            'order' => ['external_id' => $row['external_order_id'], 'amount' => $row['amount'], 'currency' => $row['currency']],
        ];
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
                $sql === 'ROLLBACK' => $this->rollback(),
                $sql === 'COMMIT' => $this->commit(),
                str_starts_with($sql, 'SELECT installation_id') => self::INSTALLATION,
                preg_match('/\ASELECT (?:GET_LOCK|RELEASE_LOCK|IS_USED_LOCK)\(/', $sql) === 1 => 1,
                str_contains($sql, 'hikashop_paymos_connection') => $this->connectionQuery($sql),
                str_contains($sql, 'hikashop_paymos_attempt') => $this->attempt($sql),
                str_contains($sql, 'hikashop_paymos_event') => $this->event($sql),
                str_contains($sql, 'hikashop_paymos_effect') => $this->effect($sql),
                str_starts_with($sql, 'SELECT ') && str_contains($sql, '`#__hikashop_paymos_refund`') => null,
                str_contains($sql, 'hikashop_order_product') => $this->orderProducts,
                str_contains($sql, 'hikashop_product') => $this->productsQuery($sql),
                str_contains($sql, 'hikashop_order') => $this->order,
                str_contains($sql, 'hikashop_payment') => $this->methodQuery($sql),
                str_contains($sql, 'hikashop_currency') => 'EUR',
                str_contains($sql, 'hikashop_config') => $this->configRows,
                str_contains($sql, 'hikashop_history') => $this->countHistory($sql),
                default => throw new \LogicException('Unplanned database operation: ' . $sql),
            };
        } finally {
            $this->monitor?->stopQuery();
        }
    }

    private function begin(): bool
    {
        TestCase::assertNull($this->transaction);
        $this->transaction = [$this->attempts, $this->events, $this->effects, $this->order, $this->history];
        return true;
    }

    private function rollback(): bool
    {
        [$this->attempts, $this->events, $this->effects, $this->order, $this->history] = $this->transaction;
        $this->transaction = null;
        return true;
    }

    private function commit(): bool
    {
        $this->transaction = null;
        return true;
    }

    private function attempt(string $sql): mixed
    {
        if (str_starts_with($sql, 'SELECT')) {
            if (preg_match("/(?:external_order_id|invoice_id) = '([^']+)'/", $sql, $match)) {
                foreach ($this->attempts as $row) {
                    if (in_array($match[1], [$row['external_order_id'], $row['invoice_id']], true)) {
                        return $row;
                    }
                }
                return null;
            }
            if (preg_match('/AND generation = (\d+)/', $sql, $match)) {
                return $this->attempts[(int) $match[1]] ?? null;
            }
            return $this->attempts === [] ? null : end($this->attempts);
        }
        if (str_starts_with($sql, 'INSERT')) {
            [, $generation, $method, $environment, $project, $externalId, $amount, $currency, $productsJson] = self::insertValues($sql);
            $this->attempts[(int) $generation] = [
                'order_id' => 42, 'generation' => $generation, 'method_id' => $method, 'environment' => $environment,
                'project_id' => $project, 'external_order_id' => $externalId, 'amount' => $amount,
                'currency' => $currency, 'products_json' => $productsJson,
                'invoice_id' => null, 'payment_url' => null, 'status' => 'creating', 'review_reason' => null,
            ];
            return true;
        }

        preg_match('/AND generation = (\d+)/', $sql, $match);
        $generation = (int) $match[1];
        foreach (['invoice_id', 'payment_url', 'status'] as $field) {
            if (preg_match("/\b$field = '([^']+)'/", $sql, $value)) {
                $this->attempts[$generation][$field] = $value[1];
            }
        }
        if (preg_match("/review_reason = CASE WHEN BINARY review_reason = '([^']+)' THEN NULL ELSE review_reason END/", $sql, $value)) {
            TestCase::assertNotNull($this->transaction);
            if ($this->attempts[$generation]['review_reason'] === $value[1]) {
                $this->attempts[$generation]['review_reason'] = null;
            }
        } elseif (preg_match("/review_reason = '([^']+)'/", $sql, $value)) {
            $this->attempts[$generation]['review_reason'] = $value[1];
        }
        return true;
    }

    private function event(string $sql): mixed
    {
        if (str_starts_with($sql, 'INSERT')) {
            [, $id, $token, $lease, $expiry] = self::insertValues($sql);
            $this->events[$id] ??= ['token' => $token, 'lease_until' => (int) $lease, 'expires_at' => (int) $expiry, 'committed' => 0];
            return true;
        }
        if (!preg_match("/event_id = '([^']+)'/", $sql, $id)) {
            return true; // Bounded expiry pruning is independent of the selected row.
        }
        $id = $id[1];
        $row = $this->events[$id] ?? null;
        if (str_starts_with($sql, 'SELECT token')) {
            return $row['committed'] === 0 ? $row['token'] : null;
        }
        if (str_starts_with($sql, 'SELECT committed')) {
            return ($row['committed'] ?? null) === 1 && $row['expires_at'] > time() ? 1 : null;
        }
        if (str_contains($sql, 'SET committed = 1')) {
            TestCase::assertNotNull($this->transaction);
            if ($this->failNextEventCommit) {
                $this->failNextEventCommit = false;
                throw new \RuntimeException('fixture event commit failed');
            }
            if (self::ownedEvent($sql, $row) && $row['lease_until'] > time()) {
                $this->events[$id]['committed'] = 1;
                $this->affected = 1;
            }
            return true;
        }
        if (str_starts_with($sql, 'DELETE')) {
            if (self::ownedEvent($sql, $row)) {
                unset($this->events[$id]);
            }
            return true;
        }
        if ($row !== null && ($row['expires_at'] <= time() || ($row['committed'] === 0 && $row['lease_until'] <= time()))) {
            preg_match("/SET token = '([^']+)', lease_until = (\d+), expires_at = (\d+)/", $sql, $claim);
            $this->events[$id] = ['token' => $claim[1], 'lease_until' => (int) $claim[2], 'expires_at' => (int) $claim[3], 'committed' => 0];
        }
        return true;
    }

    private function effect(string $sql): mixed
    {
        if (str_starts_with($sql, 'INSERT')) {
            [, $invoiceId, , $marker] = self::insertValues($sql);
            $this->effects[$invoiceId] = ['marker' => $marker];
            return true;
        }
        preg_match("/invoice_id = '([^']+)'/", $sql, $match);
        return $this->effects[$match[1]] ?? null;
    }

    private function connectionQuery(string $sql): mixed
    {
        if (isset($this->connections[17])) {
            $this->connections[17]['mode'] = $this->mode;
        }
        if (str_contains($sql, 'WHERE credentials_envelope IS NOT NULL')) {
            $rows = [];
            foreach ($this->connections as $id => $row) {
                if (($row['credentials_envelope'] ?? null) !== null) {
                    $rows[] = ['method_id' => $id];
                }
            }
            return $rows;
        }
        if (preg_match('/WHERE method_id = (\d+)/', $sql, $match)) {
            return $this->connections[(int) $match[1]] ?? null;
        }
        return null;
    }

    private function methodQuery(string $sql): ?array
    {
        if (preg_match('/WHERE payment_id = (\d+)/', $sql, $match)) {
            return $this->methods[(int) $match[1]] ?? null;
        }
        return null;
    }

    private function countHistory(string $sql): int
    {
        preg_match("/history_data = '([^']+)'/", $sql, $match);
        $allowedStatuses = null;
        if (preg_match("/history_new_status = '([^']+)'/", $sql, $sMatch)) {
            $allowedStatuses = [$sMatch[1]];
        } elseif (preg_match('/history_new_status IN \(([^)]+)\)/', $sql, $inMatch)) {
            preg_match_all("/'([^']+)'/", $inMatch[1], $all);
            $allowedStatuses = $all[1];
        }
        return count(array_filter($this->history, static function (array $entry) use ($match, $allowedStatuses): bool {
            return $entry['marker'] === $match[1]
                && ($allowedStatuses === null || in_array($entry['status'], $allowedStatuses, true));
        }));
    }

    private function productsQuery(string $sql): array
    {
        preg_match('/WHERE product_id IN \(([^)]+)\)/', $sql, $match);
        $ids = array_map('trim', explode(',', $match[1]));
        return array_values(array_filter(
            $this->products,
            static fn (array $row): bool => in_array((string) $row['product_id'], $ids, true)
        ));
    }

    private static function insertValues(string $sql): array
    {
        $pos = strpos($sql, 'VALUES (');
        TestCase::assertNotFalse($pos);
        $len = strlen($sql);
        $i = $pos + 8;
        $values = [];
        while ($i < $len) {
            while ($i < $len && $sql[$i] === ' ') {
                $i++;
            }
            if ($i >= $len || $sql[$i] === ')') {
                break;
            }
            if ($sql[$i] === "'") {
                $i++;
                $val = '';
                while ($i < $len) {
                    if ($sql[$i] === "'") {
                        if ($i + 1 < $len && $sql[$i + 1] === "'") {
                            $val .= "'";
                            $i += 2;
                            continue;
                        }
                        $i++;
                        break;
                    }
                    $val .= $sql[$i];
                    $i++;
                }
                $values[] = $val;
            } else {
                $start = $i;
                while ($i < $len && $sql[$i] !== ',' && $sql[$i] !== ')') {
                    $i++;
                }
                $token = trim(substr($sql, $start, $i - $start));
                $values[] = strtoupper($token) === 'NULL' ? null : $token;
            }
            while ($i < $len && $sql[$i] === ' ') {
                $i++;
            }
            if ($i < $len && $sql[$i] === ',') {
                $i++;
            }
        }
        return $values;
    }

    private static function ownedEvent(string $sql, ?array $row): bool
    {
        return $row !== null && $row['committed'] === 0 && str_contains($sql, "token = '" . $row['token'] . "'");
    }
}
