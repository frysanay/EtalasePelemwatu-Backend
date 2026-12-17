<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PageSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_rute_utama_dan_kesehatan_backend_merespons_200(): void
    {
        $this->getJson('/')
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $this->get('/up')->assertOk();

        $this->getJson('/api/status')
            ->assertOk()
            ->assertJsonPath('status', 'success');
    }

    public function test_rute_tidak_ada_mengembalikan_404_json(): void
    {
        $this->get('/tidak-ada')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json');
    }
}
