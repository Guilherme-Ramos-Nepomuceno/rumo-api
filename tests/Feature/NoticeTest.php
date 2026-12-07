<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notices\Notifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/** Avisos do sino (ADR-026): cada pessoa vê só os seus, e abrir marca como vistos. */
class NoticeTest extends TestCase
{
    use RefreshDatabase;

    public function test_lista_so_os_avisos_da_pessoa_com_os_nao_vistos(): void
    {
        $ana = User::factory()->create();
        $bruno = User::factory()->create();
        Notifier::notify($ana, 'convite', 'Bruno convidou você para Reforma', '/projetos');
        $this->travel(1)->minutes();
        Notifier::notify($ana, 'bastao', 'O bastão de Orçar a bancada ficou livre');
        Notifier::notify($bruno, 'convite', 'Aviso do Bruno');

        $this->actingAsJwt($ana)
            ->getJson('/api/v1/notices')
            ->assertOk()
            ->assertJsonPath('unread_count', 2)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.text', 'O bastão de Orçar a bancada ficou livre')
            ->assertJsonPath('data.0.link', null)
            ->assertJsonPath('data.1.link', '/projetos');
    }

    public function test_marcar_como_vistos_vale_so_para_a_propria_pessoa(): void
    {
        $ana = User::factory()->create();
        $bruno = User::factory()->create();
        Notifier::notify($ana, 'convite', 'Para a Ana');
        Notifier::notify($bruno, 'convite', 'Para o Bruno');

        $this->actingAsJwt($ana)->postJson('/api/v1/notices/read')->assertNoContent();

        $this->actingAsJwt($ana)->getJson('/api/v1/notices')->assertJsonPath('unread_count', 0);
        $this->actingAsJwt($bruno)->getJson('/api/v1/notices')->assertJsonPath('unread_count', 1);
    }

    public function test_o_link_do_aviso_e_sempre_um_caminho_do_app(): void
    {
        $ana = User::factory()->create();

        foreach (['https://fora.example.com', '//fora.example.com', 'javascript:alert(1)'] as $link) {
            try {
                Notifier::notify($ana, 'convite', 'x', $link);
                $this->fail("aceitou {$link}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_sem_login_retorna_401(): void
    {
        $this->getJson('/api/v1/notices')->assertUnauthorized();
    }
}
