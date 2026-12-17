<?php

namespace Tests\Feature;

use App\Models\Mahasiswa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MahasiswaApiTest extends TestCase
{
    use RefreshDatabase;

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'nim' => '230001',
            'nama' => 'Ayu Lestari',
            'angkatan' => 2023,
            'jurusan' => 'Teknologi Informasi',
        ], $overrides);
    }

    public function test_correlation_id_is_echoed_or_generated(): void
    {
        $custom = $this->getJson('/api/v1/mahasiswa', [
            'X-Correlation-ID' => 'kelompok-01-uji-01',
        ]);

        $custom->assertOk()
            ->assertHeader('X-Correlation-ID', 'kelompok-01-uji-01');

        $auto = $this->getJson('/api/v1/mahasiswa');
        $auto->assertOk();
        $generatedId = $auto->headers->get('X-Correlation-ID');
        $this->assertNotEmpty($generatedId);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $generatedId
        );
    }

    public function test_post_without_idempotency_key_returns_400(): void
    {
        $response = $this->postJson('/api/v1/mahasiswa', $this->validPayload());

        $response->assertStatus(400)
            ->assertJson([
                'success' => false,
                'message' => 'Header Idempotency-Key wajib diisi.',
                'data' => null,
            ]);

        $this->assertDatabaseCount('mahasiswas', 0);
    }

    public function test_post_with_idempotency_key_creates_replays_and_rejects_conflict(): void
    {
        $payload = $this->validPayload();

        // Skenario 2: POST pertama dengan Idempotency-Key valid -> 201
        $first = $this->withHeaders([
            'Idempotency-Key' => 'mhs-230001-v1',
        ])->postJson('/api/v1/mahasiswa', $payload);

        $first->assertStatus(201)
            ->assertHeader('Idempotency-Replayed', 'false')
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.nim', '230001')
            ->assertJsonPath('data.nama', 'Ayu Lestari');

        $this->assertDatabaseCount('mahasiswas', 1);

        // Skenario 3: Ulangi request dengan key dan payload sama -> 201, data tidak bertambah
        $replay = $this->withHeaders([
            'Idempotency-Key' => 'mhs-230001-v1',
        ])->postJson('/api/v1/mahasiswa', $payload);

        $replay->assertStatus(201)
            ->assertHeader('Idempotency-Replayed', 'true')
            ->assertJsonPath('data.id', $first->json('data.id'));

        $this->assertDatabaseCount('mahasiswas', 1);

        // Skenario 4: Key sama, payload berbeda -> 409
        $conflict = $this->withHeaders([
            'Idempotency-Key' => 'mhs-230001-v1',
        ])->postJson('/api/v1/mahasiswa', $this->validPayload([
            'nama' => 'Ayu Berbeda',
        ]));

        $conflict->assertStatus(409)
            ->assertJson([
                'success' => false,
                'message' => 'Idempotency-Key telah dipakai untuk payload berbeda.',
                'data' => null,
            ]);

        $this->assertDatabaseCount('mahasiswas', 1);
    }

    public function test_post_with_invalid_data_or_duplicate_nim_returns_422(): void
    {
        // Skenario 5: NIM kosong dan angkatan 1999 -> 422
        $invalid = $this->withHeaders([
            'Idempotency-Key' => 'mhs-invalid-01',
        ])->postJson('/api/v1/mahasiswa', [
            'nim' => '',
            'nama' => 'Budi',
            'angkatan' => 1999,
            'jurusan' => 'Teknologi Informasi',
        ]);

        $invalid->assertStatus(422)
            ->assertJsonValidationErrors(['nim', 'angkatan']);

        // NIM duplikat dengan Idempotency-Key baru -> 422
        Mahasiswa::create($this->validPayload());

        $duplicate = $this->withHeaders([
            'Idempotency-Key' => 'mhs-dup-01',
        ])->postJson('/api/v1/mahasiswa', $this->validPayload());

        $duplicate->assertStatus(422)
            ->assertJsonValidationErrors(['nim']);
    }

    public function test_pagination_filter_and_search(): void
    {
        Mahasiswa::create($this->validPayload(['nim' => '230001', 'nama' => 'Ayu Lestari', 'angkatan' => 2023, 'jurusan' => 'Teknologi Informasi']));
        Mahasiswa::create($this->validPayload(['nim' => '230002', 'nama' => 'Made Pratama', 'angkatan' => 2023, 'jurusan' => 'Teknik Elektro']));
        Mahasiswa::create($this->validPayload(['nim' => '240001', 'nama' => 'Putu Sari', 'angkatan' => 2024, 'jurusan' => 'Teknologi Informasi']));

        // Skenario 6: Pagination
        $paginated = $this->getJson('/api/v1/mahasiswa?per_page=2&page=1');
        $paginated->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2);

        // Skenario 7: Filter angkatan
        $byAngkatan = $this->getJson('/api/v1/mahasiswa?angkatan=2023');
        $byAngkatan->assertOk()
            ->assertJsonCount(2, 'data');

        // Filter jurusan
        $byJurusan = $this->getJson('/api/v1/mahasiswa?jurusan=Teknologi%20Informasi');
        $byJurusan->assertOk()
            ->assertJsonCount(2, 'data');

        // Skenario 8: Search nama/NIM
        $search = $this->getJson('/api/v1/mahasiswa?search=Ayu');
        $search->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.nim', '230001');
    }

    public function test_show_update_delete_and_404_json(): void
    {
        $mahasiswa = Mahasiswa::create($this->validPayload());

        // Detail 200
        $show = $this->getJson("/api/v1/mahasiswa/{$mahasiswa->id}");
        $show->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.nim', '230001');

        // Skenario 9: PATCH ubah jurusan -> 200
        $update = $this->patchJson("/api/v1/mahasiswa/{$mahasiswa->id}", [
            'jurusan' => 'Sistem Informasi',
        ]);
        $update->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.jurusan', 'Sistem Informasi');

        // Skenario 10: DELETE -> 200
        $delete = $this->deleteJson("/api/v1/mahasiswa/{$mahasiswa->id}");
        $delete->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Mahasiswa berhasil dihapus.',
                'data' => null,
            ]);

        $this->assertDatabaseCount('mahasiswas', 0);

        // Detail 404 tanpa header Accept: application/json tetap mengembalikan JSON
        $notFound = $this->get("/api/v1/mahasiswa/{$mahasiswa->id}");
        $notFound->assertStatus(404)
            ->assertHeader('Content-Type', 'application/json');
    }
}
