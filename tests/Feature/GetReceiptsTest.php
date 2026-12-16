<?php

/** @noinspection PhpUnhandledExceptionInspection */

use Dru1x\ExpoPush\ExpoPush;
use Dru1x\ExpoPush\PushError\PushErrorCode;
use Dru1x\ExpoPush\PushReceipt\FailedPushReceipt;
use Dru1x\ExpoPush\PushReceipt\PushReceipt;
use Dru1x\ExpoPush\PushReceipt\PushReceiptIdList;
use Dru1x\ExpoPush\PushReceipt\SuccessfulPushReceipt;
use Dru1x\ExpoPush\Request\GetReceiptsRequest;
use Dru1x\ExpoPush\Support\PushStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Saloon\Config;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

class GetReceiptsTest extends TestCase
{
    protected MockClient $mockClient;
    protected ExpoPush $service;

    protected function setUp(): void
    {
        parent::setUp();

        MockClient::destroyGlobal();

        $this->mockClient = new MockClient();
        $this->service    = new ExpoPush();

        $this->service->withMockClient($this->mockClient);

        Config::preventStrayRequests();
    }

    #[Test]
    public function get_receipts_handles_push_receipt_id_collection(): void
    {
        $responseData = [
            'data' => [
                'XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX' => ['status' => 'ok'],
                'YYYYYYYY-YYYY-YYYY-YYYY-YYYYYYYYYYYY' => ['status' => 'ok'],
                'ZZZZZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZZZZZZZZZ' => ['status' => 'ok'],
            ],
        ];

        $this->mockClient->addResponse(
            MockResponse::make(
                body: $responseData,
                headers: ['Content-Type' => 'application/json'],
            ),
        );

        $receiptIds = new PushReceiptIdList([
            'XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX',
            'YYYYYYYY-YYYY-YYYY-YYYY-YYYYYYYYYYYY',
            'ZZZZZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZZZZZZZZZ',
        ]);

        $result = $this->service->getReceipts($receiptIds);

        $this->mockClient->assertSentCount(1, GetReceiptsRequest::class);

        $this->assertCount(3, $result->receipts);

        foreach ($result->receipts as $receipt) {
            $this->assertEquals(PushStatus::Ok, $receipt->status);
            $this->assertTrue($receiptIds->contains($receipt->id));
            ;
        }
    }

    #[Test]
    public function get_receipts_handles_push_receipt_id_array(): void
    {
        $responseData = [
            'data' => [
                'XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX' => ['status' => 'ok'],
                'YYYYYYYY-YYYY-YYYY-YYYY-YYYYYYYYYYYY' => ['status' => 'ok'],
                'ZZZZZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZZZZZZZZZ' => ['status' => 'ok'],
            ],
        ];

        $this->mockClient->addResponse(
            MockResponse::make(
                body: $responseData,
                headers: ['Content-Type' => 'application/json'],
            ),
        );

        $receiptIds = [
            'XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX',
            'YYYYYYYY-YYYY-YYYY-YYYY-YYYYYYYYYYYY',
            'ZZZZZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZZZZZZZZZ',
        ];

        $result = $this->service->getReceipts($receiptIds);

        $this->mockClient->assertSentCount(1, GetReceiptsRequest::class);

        $this->assertCount(3, $result->receipts);

        foreach ($result->receipts as $receipt) {
            $this->assertEquals(PushStatus::Ok, $receipt->status);
            $this->assertTrue(in_array($receipt->id, $receiptIds));
        }
    }

    #[Test]
    public function get_receipts_does_not_send_requests_for_empty_collection(): void
    {
        $result = $this->service->getReceipts(new PushReceiptIdList());

        $this->mockClient->assertSentCount(0, GetReceiptsRequest::class);

        $this->assertCount(0, $result->receipts);
        $this->assertFalse($result->hasErrors());
    }

    #[Test]
    public function get_receipts_omits_receipts_for_request_errors(): void
    {
        $receiptIds = $this->generatePushReceiptIds(10000);

        foreach ($receiptIds->chunk(1000) as $index => $receiptIdChunk) {

            if ($index === 5) {
                $this->mockClient->addResponse(
                    MockResponse::make(
                        body: [
                            'errors' => [
                                [
                                    'code'    => 'PUSH_TOO_MANY_RECEIPTS',
                                    'message' => 'You are trying to get more than 1000 push receipts in one request',
                                ],
                            ],
                        ],
                        status: 400,
                        headers: ['Content-Type' => 'application/json'],
                    ),
                );

                continue;
            }

            $responseBody = [
                'data' => array_combine(
                    $receiptIdChunk->toArray(),
                    array_fill(0, count($receiptIdChunk), ['status' => 'ok']),
                ),
            ];

            $this->mockClient->addResponse(
                MockResponse::make(
                    body: $responseBody,
                    headers: ['Content-Type' => 'application/json'],
                ),
            );
        }

        $result = $this->service->getReceipts($receiptIds);

        $this->mockClient->assertSentCount(10, GetReceiptsRequest::class);

        $this->assertCount(9000, $result->receipts);

        $ids = $receiptIds->toArray();

        $this->assertInstanceOf(PushReceipt::class, $result->receipts->get($ids[4999]));
        $this->assertNull($result->receipts->get($ids[5000]));
        $this->assertNull($result->receipts->get($ids[5999]));
        $this->assertInstanceOf(PushReceipt::class, $result->receipts->get($ids[6000]));

        foreach ($result->receipts as $id => $receipt) {
            $this->assertSame($id, $receipt->id);
        }

        $this->assertTrue($result->hasErrors());
        $this->assertCount(1, $result->errors);

        $error = $result->errors->get(0);
        $this->assertEquals(PushErrorCode::PushTooManyReceipts, $error->code);
        $this->assertEquals(5000, $error->startIndex);
        $this->assertEquals(5999, $error->endIndex);
    }

    #[Test]
    public function get_receipts_keys_receipts_by_id_when_expo_omits_receipts_that_are_not_ready(): void
    {
        $receiptIds = $this->generatePushReceiptIds(2500);

        $omittedIds = [];
        $failedIds  = [];

        foreach (array_chunk($receiptIds->toArray(), GetReceiptsRequest::MAX_RECEIPT_COUNT, preserve_keys: true) as $chunk) {
            $data = [];

            foreach ($chunk as $index => $id) {

                // Expo omits receipts that aren't ready yet, rather than returning them as null
                if ($index % 7 === 3) {
                    $omittedIds[] = $id;
                    continue;
                }

                if ($index % 5 === 0) {
                    $failedIds[] = $id;
                    $data[$id]   = [
                        'status'  => 'error',
                        'message' => '"ExponentPushToken[xxxxxxxxxxxxxxxxxxxxxx]" is not a registered push notification recipient',
                        'details' => [
                            'error'         => 'DeviceNotRegistered',
                            'expoPushToken' => 'ExponentPushToken[xxxxxxxxxxxxxxxxxxxxxx]',
                        ],
                    ];
                    continue;
                }

                $data[$id] = ['status' => 'ok'];
            }

            $this->mockClient->addResponse(
                MockResponse::make(
                    body: ['data' => $data],
                    headers: ['Content-Type' => 'application/json'],
                ),
            );
        }

        $result = $this->service->getReceipts($receiptIds);

        $this->mockClient->assertSentCount(3, GetReceiptsRequest::class);

        $this->assertFalse($result->hasErrors());
        $this->assertCount(2500 - count($omittedIds), $result->receipts);

        foreach ($result->receipts as $id => $receipt) {
            $this->assertSame($id, $receipt->id);
        }

        foreach ($omittedIds as $id) {
            $this->assertNull($result->receipts->get($id));
        }

        foreach ($failedIds as $id) {
            $this->assertInstanceOf(FailedPushReceipt::class, $result->receipts->get($id));
        }

        foreach (array_diff($receiptIds->toArray(), $omittedIds, $failedIds) as $id) {
            $this->assertInstanceOf(SuccessfulPushReceipt::class, $result->receipts->get($id));
        }
    }

    #[Test]
    public function get_receipts_reports_correct_end_index_for_partial_final_batch(): void
    {
        $receiptIds = $this->generatePushReceiptIds(10500);

        foreach ($receiptIds->chunk(1000) as $index => $receiptIdChunk) {

            if ($index === 10) {
                $this->mockClient->addResponse(
                    MockResponse::make(
                        body: [
                            'errors' => [
                                [
                                    'code'    => 'PUSH_TOO_MANY_RECEIPTS',
                                    'message' => 'You are trying to get more than 1000 push receipts in one request',
                                ],
                            ],
                        ],
                        status: 400,
                        headers: ['Content-Type' => 'application/json'],
                    ),
                );

                continue;
            }

            $responseBody = [
                'data' => array_combine(
                    $receiptIdChunk->toArray(),
                    array_fill(0, count($receiptIdChunk), ['status' => 'ok']),
                ),
            ];

            $this->mockClient->addResponse(
                MockResponse::make(
                    body: $responseBody,
                    headers: ['Content-Type' => 'application/json'],
                ),
            );
        }

        $result = $this->service->getReceipts($receiptIds);

        $this->mockClient->assertSentCount(11, GetReceiptsRequest::class);

        $this->assertCount(10000, $result->receipts);

        $this->assertTrue($result->hasErrors());
        $this->assertCount(1, $result->errors);

        $error = $result->errors->get(0);
        $this->assertEquals(PushErrorCode::PushTooManyReceipts, $error->code);
        $this->assertEquals(10000, $error->startIndex);
        $this->assertEquals(10499, $error->endIndex);
    }

    #[Test]
    public function get_receipts_exposes_push_errors_for_each_request_error(): void
    {
        $receiptIds = $this->generatePushReceiptIds(10000);

        foreach ($receiptIds->chunk(1000) as $index => $receiptIdChunk) {

            if ($index === 5) {
                $this->mockClient->addResponse(
                    MockResponse::make(
                        body: [
                            'errors' => [
                                [
                                    'code'    => 'PUSH_TOO_MANY_RECEIPTS',
                                    'message' => 'You are trying to get more than 1000 push receipts in one request',
                                ],
                            ],
                        ],
                        status: 400,
                        headers: ['Content-Type' => 'application/json'],
                    ),
                );

                continue;
            }

            $responseBody = [
                'data' => array_combine(
                    $receiptIdChunk->toArray(),
                    array_fill(0, count($receiptIdChunk), ['status' => 'ok']),
                ),
            ];

            $this->mockClient->addResponse(
                MockResponse::make(
                    body: $responseBody,
                    headers: ['Content-Type' => 'application/json'],
                ),
            );
        }

        $result = $this->service->getReceipts($receiptIds);

        $this->mockClient->assertSentCount(10, GetReceiptsRequest::class);

        $this->assertTrue($result->hasErrors());
        $this->assertCount(1, $result->errors);
        $this->assertEquals(PushErrorCode::PushTooManyReceipts, $result->errors->get(0)->code);
    }

    #[Test]
    public function get_receipts_records_errors_from_a_successful_response_without_data(): void
    {
        $this->addJsonResponse([
            'errors' => [['code' => 'PUSH_TOO_MANY_RECEIPTS', 'message' => 'Too many receipts']],
        ]);

        $result = $this->service->getReceipts($this->generatePushReceiptIds(3));

        $this->assertCount(0, $result->receipts);
        $this->assertCount(1, $result->errors);
        $this->assertEquals(PushErrorCode::PushTooManyReceipts, $result->errors->get(0)->code);
    }

    #[Test]
    public function get_receipts_records_an_error_for_a_successful_response_with_neither_data_nor_errors(): void
    {
        $this->addJsonResponse([]);

        $result = $this->service->getReceipts($this->generatePushReceiptIds(3));

        $this->assertCount(0, $result->receipts);
        $this->assertCount(1, $result->errors);
        $this->assertEquals(PushErrorCode::Failed, $result->errors->get(0)->code);
    }

    #[Test]
    public function get_receipts_records_an_error_for_an_unrecognised_receipt_status(): void
    {
        $this->addJsonResponse([
            'data' => ['XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX' => ['status' => 'pending']],
        ]);

        $result = $this->service->getReceipts(['XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX']);

        $this->assertCount(0, $result->receipts);
        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('unrecognised status', $result->errors->get(0)->message);
    }

    #[Test]
    public function get_receipts_accepts_an_error_receipt_without_a_message_or_with_an_invalid_details_token(): void
    {
        $this->addJsonResponse([
            'data' => [
                'XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX' => ['status' => 'error', 'details' => ['error' => 'MessageTooBig']],
                'YYYYYYYY-YYYY-YYYY-YYYY-YYYYYYYYYYYY' => ['status' => 'error', 'message' => 'Bad', 'details' => ['expoPushToken' => 'nope']],
            ],
        ]);

        $result = $this->service->getReceipts(['XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX', 'YYYYYYYY-YYYY-YYYY-YYYY-YYYYYYYYYYYY']);

        $this->assertFalse($result->hasErrors());

        $first = $result->receipts->get('XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX');
        $this->assertInstanceOf(FailedPushReceipt::class, $first);
        $this->assertSame('', $first->message);

        $second = $result->receipts->get('YYYYYYYY-YYYY-YYYY-YYYY-YYYYYYYYYYYY');
        $this->assertInstanceOf(FailedPushReceipt::class, $second);
        $this->assertNull($second->details->expoPushToken);
    }

    #[Test]
    #[DataProvider('malformedReceiptResponses')]
    public function get_receipts_records_an_error_for_a_malformed_response(string $body, string $expectedMessage): void
    {
        $this->mockClient->addResponse(
            MockResponse::make(body: $body, headers: ['Content-Type' => 'application/json']),
        );

        $result = $this->service->getReceipts(['XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX']);

        $this->assertCount(0, $result->receipts);
        $this->assertCount(1, $result->errors);
        $this->assertEquals(PushErrorCode::Failed, $result->errors->get(0)->code);
        $this->assertStringContainsString($expectedMessage, $result->errors->get(0)->message);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function malformedReceiptResponses(): array
    {
        return [
            'data is not a map'        => ['{"data": "nope"}', 'did not contain a map of push receipts'],
            'receipt is not an object' => ['{"data": {"XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX": "nope"}}', "is not an object"],
        ];
    }

    // Helpers ----

    /**
     * @param array<string, mixed> $body
     */
    protected function addJsonResponse(array $body): void
    {
        $this->mockClient->addResponse(
            MockResponse::make(body: $body, headers: ['Content-Type' => 'application/json']),
        );
    }

    protected function generatePushReceiptIds(int $count): PushReceiptIdList
    {
        $receiptIds = [];

        for ($i = 0; $i < $count; $i++) {
            $receiptIds[] = $this->generatePushReceiptId();
        }

        return new PushReceiptIdList($receiptIds);
    }

    protected function generatePushReceiptId(): string
    {
        $data    = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
