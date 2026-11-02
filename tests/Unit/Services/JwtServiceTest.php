<?php

namespace Tests\Unit\Services;

use App\Services\JwtService;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\SignatureInvalidException;
use Tests\TestCase;
use UnexpectedValueException;

class JwtServiceTest extends TestCase
{
    private JwtService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new JwtService;
    }

    public function test_encode_gera_jwt_com_tres_partes(): void
    {
        $token = $this->service->encode('8f7a3c1e-0000-4000-8000-000000000001');

        $this->assertCount(3, explode('.', $token));
    }

    public function test_decode_devolve_o_id_do_usuario(): void
    {
        $id = '8f7a3c1e-0000-4000-8000-000000000001';

        $payload = $this->service->decode($this->service->encode($id));

        $this->assertSame($id, $payload->id);
    }

    public function test_expiracao_respeita_o_ttl_configurado(): void
    {
        config(['jwt.ttl' => 3600]);

        $antes = time();
        $payload = $this->service->decode($this->service->encode('abc'));
        $depois = time();

        $this->assertGreaterThanOrEqual($antes + 3600, $payload->exp);
        $this->assertLessThanOrEqual($depois + 3600, $payload->exp);
    }

    public function test_ttl_padrao_e_de_uma_semana(): void
    {
        $this->assertSame(604800, config('jwt.ttl'));
    }

    public function test_token_expirado_e_rejeitado(): void
    {
        config(['jwt.ttl' => -60]);
        $token = $this->service->encode('abc');

        $this->expectException(ExpiredException::class);
        $this->service->decode($token);
    }

    public function test_token_assinado_com_outro_segredo_e_rejeitado(): void
    {
        config(['jwt.secret' => 'outro-segredo-de-teste-0123456789abcdef0123456789abcdef']);
        $token = $this->service->encode('abc');
        config(['jwt.secret' => self::TEST_JWT_SECRET]);

        $this->expectException(SignatureInvalidException::class);
        $this->service->decode($token);
    }

    public function test_payload_adulterado_e_rejeitado(): void
    {
        [$header, , $signature] = explode('.', $this->service->encode('usuario-a'));
        $payloadFalso = rtrim(strtr(base64_encode(json_encode([
            'id' => 'usuario-b',
            'exp' => time() + 3600,
        ])), '+/', '-_'), '=');

        $this->expectException(SignatureInvalidException::class);
        $this->service->decode("{$header}.{$payloadFalso}.{$signature}");
    }

    public function test_cada_token_tem_jti_proprio(): void
    {
        $a = $this->service->decode($this->service->encode('abc'));
        $b = $this->service->decode($this->service->encode('abc'));

        $this->assertNotEmpty($a->jti);
        $this->assertNotSame($a->jti, $b->jti);
    }

    public function test_token_revogado_fica_revogado_e_os_outros_nao(): void
    {
        $revogado = $this->service->decode($this->service->encode('abc'));
        $outro = $this->service->decode($this->service->encode('abc'));

        $this->assertFalse($this->service->isRevoked($revogado));

        $this->service->revoke($revogado);

        $this->assertTrue($this->service->isRevoked($revogado));
        $this->assertFalse($this->service->isRevoked($outro));
    }

    public function test_token_sem_jti_e_tratado_como_revogado(): void
    {
        $this->assertTrue($this->service->isRevoked((object) ['id' => 'abc', 'exp' => time() + 3600]));
    }

    public function test_token_malformado_e_rejeitado(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->service->decode('isto-nao-e-um-jwt');
    }
}
