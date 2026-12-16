<?php

/** @noinspection PhpUnhandledExceptionInspection */

namespace Dru1x\ExpoPush\Tests\Unit\Request;

use Dru1x\ExpoPush\ExpoPushConnector;
use Dru1x\ExpoPush\PushReceipt\FailedPushReceipt;
use Dru1x\ExpoPush\PushReceipt\PushReceiptErrorCode;
use Dru1x\ExpoPush\PushReceipt\PushReceiptIdList;
use Dru1x\ExpoPush\PushReceipt\PushReceiptMap;
use Dru1x\ExpoPush\PushReceipt\SuccessfulPushReceipt;
use Dru1x\ExpoPush\Request\GetReceiptsRequest;
use JsonException;
use OverflowException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Saloon\Config;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use UnexpectedValueException;

class GetReceiptsRequestTest extends TestCase
{
    protected MockClient $mockClient;
    protected ExpoPushConnector $connector;

    protected function setUp(): void
    {
        parent::setUp();

        MockClient::destroyGlobal();

        $this->mockClient = new MockClient();
        $this->connector  = (new ExpoPushConnector())->withMockClient($this->mockClient);

        Config::preventStrayRequests();
    }

    #[Test]
    public function body_compresses_when_size_is_over_one_kib(): void
    {
        // Approximately 1800 bytes of data
        $receiptIds = array_fill(0, 50, 'XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX');

        $request = new GetReceiptsRequest(
            new PushReceiptIdList($receiptIds),
        );

        $this->mockClient->addResponse(MockResponse::make());

        $this->connector->send($request);

        $lastPendingRequest = $this->mockClient->getLastPendingRequest();

        $this->assertEquals('gzip', $lastPendingRequest->headers()->get('Content-Encoding'));
        $this->assertEquals(gzencode((string) $request->body()), $lastPendingRequest->body()->all());
    }

    #[Test]
    public function body_doesnt_compress_when_size_is_under_one_kib(): void
    {
        // Approximately 180 bytes of data
        $receiptIds = array_fill(0, 5, 'XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX');

        $request = new GetReceiptsRequest(
            new PushReceiptIdList($receiptIds),
        );

        $this->mockClient->addResponse(MockResponse::make());

        $this->connector->send($request);

        $lastPendingRequest = $this->mockClient->getLastPendingRequest();

        $this->assertNull($lastPendingRequest->headers()->get('Content-Encoding'));
    }

    #[Test]
    public function body_throws_exception_when_push_ticket_collection_is_too_large(): void
    {
        $receiptCount   = GetReceiptsRequest::MAX_RECEIPT_COUNT + 1;
        $pushReceiptIds = [];

        for ($i = 0; $i <= $receiptCount; $i++) {
            $pushReceiptIds[] = (string) $i;
        }

        $request = new GetReceiptsRequest(
            new PushReceiptIdList($pushReceiptIds),
        );

        $this->expectException(OverflowException::class);

        $request->body();
    }

    #[Test]
    public function create_dto_from_response_returns_push_receipt_map_keyed_by_id(): void
    {
        $request = new GetReceiptsRequest(
            new PushReceiptIdList(),
        );

        $this->mockClient->addResponses([
            GetReceiptsRequest::class => MockResponse::make(
                body: [
                    'data' => [
                        'XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX' => [
                            'status' => 'ok',
                        ],
                        'YYYYYYYY-YYYY-YYYY-YYYY-YYYYYYYYYYYY' => [
                            'status' => 'ok',
                        ],
                        'ZZZZZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZZZZZZZZZ' => [
                            'status'  => 'error',
                            'message' => '"ExponentPushToken[zzzzzzzzzzzzzzzzzzzzzz]" is not a registered push notification recipient',
                            'details' => [
                                'error'         => 'DeviceNotRegistered',
                                'expoPushToken' => 'ExponentPushToken[zzzzzzzzzzzzzzzzzzzzzz]',
                            ],
                        ],
                    ],
                ],
                headers: ['Content-Type' => 'application/json'],
            ),
        ]);

        $dto = $request->createDtoFromResponse(
            $this->connector->send($request),
        );

        $this->assertInstanceOf(PushReceiptMap::class, $dto);
        $this->assertCount(3, $dto);

        $this->assertInstanceOf(SuccessfulPushReceipt::class, $dto->get('XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX'));
        $this->assertEquals('XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX', $dto->get('XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX')->id);

        $this->assertInstanceOf(SuccessfulPushReceipt::class, $dto->get('YYYYYYYY-YYYY-YYYY-YYYY-YYYYYYYYYYYY'));
        $this->assertEquals('YYYYYYYY-YYYY-YYYY-YYYY-YYYYYYYYYYYY', $dto->get('YYYYYYYY-YYYY-YYYY-YYYY-YYYYYYYYYYYY')->id);

        $this->assertInstanceOf(FailedPushReceipt::class, $dto->get('ZZZZZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZZZZZZZZZ'));
        $this->assertEquals('ZZZZZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZZZZZZZZZ', $dto->get('ZZZZZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZZZZZZZZZ')->id);
    }

    #[Test]
    public function create_dto_from_response_maps_unrecognized_error_code_to_unknown(): void
    {
        $request = new GetReceiptsRequest(
            new PushReceiptIdList(),
        );

        $this->mockClient->addResponses([
            GetReceiptsRequest::class => MockResponse::make(
                body: [
                    'data' => [
                        'ZZZZZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZZZZZZZZZ' => [
                            'status'  => 'error',
                            'message' => '"ExponentPushToken[zzzzzzzzzzzzzzzzzzzzzz]" is not a registered push notification recipient',
                            'details' => [
                                'error'         => 'SomeBrandNewErrorCode',
                                'expoPushToken' => 'ExponentPushToken[zzzzzzzzzzzzzzzzzzzzzz]',
                            ],
                        ],
                    ],
                ],
                headers: ['Content-Type' => 'application/json'],
            ),
        ]);

        $dto = $request->createDtoFromResponse(
            $this->connector->send($request),
        );

        $receipt = $dto->get('ZZZZZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZZZZZZZZZ');
        $this->assertInstanceOf(FailedPushReceipt::class, $receipt);
        $this->assertEquals(PushReceiptErrorCode::Unknown, $receipt->details->error);
    }

    #[Test]
    #[DataProvider('knownErrorCodeProvider')]
    public function create_dto_from_response_maps_known_error_code(string $expoErrorString, PushReceiptErrorCode $expectedCode): void
    {
        $request = new GetReceiptsRequest(
            new PushReceiptIdList(),
        );

        $this->mockClient->addResponses([
            GetReceiptsRequest::class => MockResponse::make(
                body: [
                    'data' => [
                        'ZZZZZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZZZZZZZZZ' => [
                            'status'  => 'error',
                            'message' => '"ExponentPushToken[zzzzzzzzzzzzzzzzzzzzzz]" is not a registered push notification recipient',
                            'details' => [
                                'error'         => $expoErrorString,
                                'expoPushToken' => 'ExponentPushToken[zzzzzzzzzzzzzzzzzzzzzz]',
                            ],
                        ],
                    ],
                ],
                headers: ['Content-Type' => 'application/json'],
            ),
        ]);

        $dto = $request->createDtoFromResponse(
            $this->connector->send($request),
        );

        $receipt = $dto->get('ZZZZZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZZZZZZZZZ');
        $this->assertInstanceOf(FailedPushReceipt::class, $receipt);
        $this->assertEquals($expectedCode, $receipt->details->error);
    }

    public static function knownErrorCodeProvider(): array
    {
        return [
            'DeviceNotRegistered' => ['DeviceNotRegistered', PushReceiptErrorCode::DeviceNotRegistered],
            'InvalidCredentials'  => ['InvalidCredentials', PushReceiptErrorCode::InvalidCredentials],
            'MessageRateExceeded' => ['MessageRateExceeded', PushReceiptErrorCode::MessageRateExceeded],
            'MessageTooBig'       => ['MessageTooBig', PushReceiptErrorCode::MessageTooBig],
            'MismatchSenderId'    => ['MismatchSenderId', PushReceiptErrorCode::MismatchSenderId],
        ];
    }

    #[Test]
    #[DataProvider('missingErrorDetailsProvider')]
    public function create_dto_from_response_maps_missing_error_code_to_unknown(array $receiptData): void
    {
        $request = new GetReceiptsRequest(
            new PushReceiptIdList(),
        );

        $this->mockClient->addResponses([
            GetReceiptsRequest::class => MockResponse::make(
                body: ['data' => ['ZZZZZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZZZZZZZZZ' => $receiptData]],
                headers: ['Content-Type' => 'application/json'],
            ),
        ]);

        $dto = $request->createDtoFromResponse(
            $this->connector->send($request),
        );

        $receipt = $dto->get('ZZZZZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZZZZZZZZZ');
        $this->assertInstanceOf(FailedPushReceipt::class, $receipt);
        $this->assertEquals(PushReceiptErrorCode::Unknown, $receipt->details->error);
        $this->assertNull($receipt->details->expoPushToken);
    }

    public static function missingErrorDetailsProvider(): array
    {
        return [
            'no details'       => [['status' => 'error', 'message' => 'Something went wrong']],
            'null details'     => [['status' => 'error', 'message' => 'Something went wrong', 'details' => null]],
            'empty details'    => [['status' => 'error', 'message' => 'Something went wrong', 'details' => []]],
            'null error'       => [['status' => 'error', 'message' => 'Something went wrong', 'details' => ['error' => null]]],
            'non-string error' => [['status' => 'error', 'message' => 'Something went wrong', 'details' => ['error' => ['nested']]]],
        ];
    }

    #[Test]
    public function create_dto_from_response_throws_exception_when_body_cannot_be_decoded(): void
    {
        $request = new GetReceiptsRequest(
            new PushReceiptIdList(),
        );

        $this->mockClient->addResponses([
            GetReceiptsRequest::class => MockResponse::make(
                body: 'NOT VALID JSON',
                headers: ['Content-Type' => 'application/json'],
            ),
        ]);

        $this->expectException(UnexpectedValueException::class);

        $request->createDtoFromResponse(
            $this->connector->send($request),
        );
    }

    #[Test]
    public function body_throws_exception_when_receipt_id_collection_is_too_large(): void
    {
        $receiptIdCount = GetReceiptsRequest::MAX_RECEIPT_COUNT + 1;
        $receiptIds     = [];

        for ($i = 0; $i <= $receiptIdCount; $i++) {
            $receiptIds[] = $this->generatePushReceiptId();
        }

        $request = new GetReceiptsRequest(
            new PushReceiptIdList($receiptIds),
        );

        $this->expectException(OverflowException::class);

        $request->body();
    }

    #[Test]
    public function body_sets_expected_json_flags(): void
    {
        $request = new GetReceiptsRequest(
            new PushReceiptIdList(),
        );

        $this->assertSame(
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            $request->body()->getJsonFlags(),
        );
    }

    #[Test]
    public function body_does_not_escape_slashes(): void
    {
        $request = new GetReceiptsRequest(
            new PushReceiptIdList(['XXXX/YYYY']),
        );

        $json = (string) $request->body();

        $this->assertStringContainsString('XXXX/YYYY', $json);
        $this->assertStringNotContainsString('XXXX\/YYYY', $json);
    }

    #[Test]
    public function body_does_not_escape_unicode_characters(): void
    {
        $request = new GetReceiptsRequest(
            new PushReceiptIdList(['café-🎉']),
        );

        $json = (string) $request->body();

        $this->assertStringContainsString('café-🎉', $json);
        $this->assertStringNotContainsString('\u00e9', $json);
    }

    #[Test]
    public function body_throws_json_exception_when_data_contains_invalid_utf8(): void
    {
        $request = new GetReceiptsRequest(
            new PushReceiptIdList(["\xB1\x31"]),
        );

        $this->expectException(JsonException::class);

        (string) $request->body();
    }

    // Helpers ----

    protected function generatePushReceiptId(): string
    {
        $data    = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
