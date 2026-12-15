<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class UploadLinkTokenTest extends TestCase
{
    private const APPLICANT_ID = '11111111-1111-8111-8111-111111111111';

    /**
     * @var array<string, array{used_at: mixed, revoked_at: mixed, expires_at: mixed}>
     */
    private array $uploadRequests = [];

    private bool $hasDocument = false;

    protected function setUp(): void
    {
        parent::setUp();

        $connection = Mockery::mock(ConnectionInterface::class);
        $connection->shouldReceive('table')->andReturnUsing(fn (string $table): object => $this->queryFor($table));
        DB::shouldReceive('connection')->andReturn($connection);

        $this->addUploadRequest('current-token');
    }

    public function test_link_with_token_still_requires_email_and_last_four_phone_digits(): void
    {
        $this->get($this->verifyUrl('current-token'))->assertOk()->assertSee('Verify Applicant Email');
        $this->get($this->uploadUrl())->assertRedirect($this->verifyUrl());

        $this->post($this->verifyUrl(), ['step' => 'email', 'email' => 'wrong@example.test'])->assertSessionHasErrors('email');
        $this->post($this->verifyUrl(), ['step' => 'email', 'email' => 'candidate@example.test'])->assertRedirect($this->verifyUrl());
        $this->get($this->verifyUrl())->assertOk()->assertSee('Enter the Last 4 Phone Digits');

        $this->post($this->verifyUrl(), ['step' => 'pin', 'pin' => ['0', '0', '0', '0']])->assertSessionHasErrors('pin');
        $this->post($this->verifyUrl(), ['step' => 'pin', 'pin' => ['7', '8', '9', '0']])->assertRedirect($this->uploadUrl());
        $this->get($this->uploadUrl())->assertOk()->assertSee('Upload Technical Test');
    }

    public function test_link_without_token_or_with_unknown_token_is_not_found(): void
    {
        $this->get($this->verifyUrl())->assertNotFound();
        $this->get($this->verifyUrl('unknown-token'))->assertNotFound();
        $this->get($this->verifyUrl().'?token[]=current-token')->assertNotFound();
        $this->get($this->uploadUrl())->assertNotFound();
    }

    public function test_old_link_stays_dead_after_a_new_link_is_generated(): void
    {
        $this->get($this->verifyUrl('current-token'))->assertOk();

        $this->uploadRequests[hash('sha256', 'current-token')]['revoked_at'] = now();
        $this->addUploadRequest('new-token');

        $this->get($this->verifyUrl())->assertNotFound();
        $this->get($this->verifyUrl('current-token'))->assertNotFound();
        $this->get($this->verifyUrl('new-token'))->assertOk()->assertSee('Verify Applicant Email');
        $this->get($this->verifyUrl('current-token'))->assertNotFound();
    }

    public function test_opening_a_new_link_requires_verification_again(): void
    {
        $this->addUploadRequest('new-token');
        $this->get($this->verifyUrl('current-token'))->assertOk();
        $this->post($this->verifyUrl(), ['step' => 'email', 'email' => 'candidate@example.test']);
        $this->post($this->verifyUrl(), ['step' => 'pin', 'pin' => ['7', '8', '9', '0']]);
        $this->get($this->uploadUrl())->assertOk();

        $this->get($this->verifyUrl('new-token'))->assertOk()->assertSee('Verify Applicant Email');
        $this->get($this->uploadUrl())->assertRedirect($this->verifyUrl());
    }

    public function test_expired_link_is_not_found(): void
    {
        $this->uploadRequests[hash('sha256', 'current-token')]['expires_at'] = now()->subMinute();

        $this->get($this->verifyUrl('current-token'))->assertNotFound();
    }

    public function test_revoked_link_still_shows_the_received_page_while_the_document_exists(): void
    {
        $this->uploadRequests[hash('sha256', 'current-token')]['revoked_at'] = now();
        $this->hasDocument = true;

        $this->get($this->verifyUrl('current-token'))->assertOk()->assertSee('Technical test received');
    }

    private function addUploadRequest(string $token): void
    {
        $this->uploadRequests[hash('sha256', $token)] = [
            'used_at' => null,
            'revoked_at' => null,
            'expires_at' => now()->addDay(),
        ];
    }

    private function queryFor(string $table): object
    {
        $conditions = [];
        $query = Mockery::mock();
        $query->shouldReceive('select', 'whereNull')->andReturnSelf();
        $query->shouldReceive('where')->andReturnUsing(function (string $column, mixed $value) use ($query, &$conditions): object {
            $conditions[$column] = $value;

            return $query;
        });
        $query->shouldReceive('exists')->andReturnUsing(fn (): bool => $this->hasDocument);
        $query->shouldReceive('first')->andReturnUsing(function () use ($table, &$conditions): ?object {
            if ($table === 'applicants') {
                return (object) [
                    'id' => self::APPLICANT_ID,
                    'full_name' => 'Upload Applicant',
                    'email' => 'candidate@example.test',
                    'phone' => '081234567890',
                    'brand_key' => 'rnb',
                ];
            }

            $uploadRequest = $this->uploadRequests[$conditions['token_hash']] ?? null;

            return $uploadRequest === null ? null : (object) ['id' => 'request-id', ...$uploadRequest];
        });

        return $query;
    }

    private function verifyUrl(?string $token = null): string
    {
        return 'http://technical-test.rnb.co.id/'.self::APPLICANT_ID.'/upload-file/verify-applicant'.($token === null ? '' : '?token='.$token);
    }

    private function uploadUrl(): string
    {
        return 'http://technical-test.rnb.co.id/'.self::APPLICANT_ID.'/upload-file';
    }
}
