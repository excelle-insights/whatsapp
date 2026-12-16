<?php
declare(strict_types=1);

namespace ExcelleInsights\WhatsApp\Tests\Support;

use ExcelleInsights\WhatsApp\Auth\MetaTokenService;

final class FakeMetaTokenService extends MetaTokenService
{
    /** @var list<string> */
    public array $exchangedCodes = [];

    /** @param list<string> $grantedWabas */
    public function __construct(private string $token, private array $grantedWabas = [], private ?int $expiresIn = null)
    {
    }

    public function exchangeCode(string $code): array
    {
        $this->exchangedCodes[] = $code;
        $out = ['access_token' => $this->token, 'token_type' => 'bearer'];
        if ($this->expiresIn !== null) {
            $out['expires_in'] = $this->expiresIn;
        }
        return $out;
    }

    public function grantedWabaIds(string $accessToken): array
    {
        return $this->grantedWabas;
    }
}
