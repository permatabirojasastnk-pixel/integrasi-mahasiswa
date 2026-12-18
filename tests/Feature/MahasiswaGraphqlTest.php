<?php

namespace Tests\Feature;

use App\Models\Mahasiswa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MahasiswaGraphqlTest extends TestCase
{
    use RefreshDatabase;

    private function seedSampleData(): void
    {
        Mahasiswa::create([
            'nim' => '230001',
            'nama' => 'Ayu Lestari',
            'angkatan' => 2023,
            'jurusan' => 'Teknologi Informasi',
        ]);
        Mahasiswa::create([
            'nim' => '230003',
            'nama' => 'Komang Wijaya',
            'angkatan' => 2023,
            'jurusan' => 'Teknik Elektro',
        ]);
        Mahasiswa::create([
            'nim' => '240001',
            'nama' => 'Putu Sari',
            'angkatan' => 2024,
            'jurusan' => 'Teknologi Informasi',
        ]);
    }

    public function test_query_daftar_mahasiswa_seluruh_field_dan_pagination(): void
    {
        $this->seedSampleData();

        $query = <<<'GQL'
query DaftarMahasiswa {
    mahasiswas(first: 5, page: 1) {
        data {
            id
            nim
            nama
            angkatan
            jurusan
        }
        paginatorInfo {
            currentPage
            lastPage
            total
        }
    }
}
GQL;

        $response = $this->postJson('/graphql', ['query' => $query]);

        $response->assertOk()
            ->assertJsonPath('data.mahasiswas.paginatorInfo.currentPage', 1)
            ->assertJsonPath('data.mahasiswas.paginatorInfo.lastPage', 1)
            ->assertJsonPath('data.mahasiswas.paginatorInfo.total', 3)
            ->assertJsonCount(3, 'data.mahasiswas.data')
            ->assertJsonStructure([
                'data' => [
                    'mahasiswas' => [
                        'data' => [
                            ['id', 'nim', 'nama', 'angkatan', 'jurusan'],
                        ],
                        'paginatorInfo' => ['currentPage', 'lastPage', 'total'],
                    ],
                ],
            ]);
    }

    public function test_query_pemilihan_field_ringkas_nim_dan_nama(): void
    {
        $this->seedSampleData();

        $query = <<<'GQL'
query DaftarNamaMahasiswa {
    mahasiswas(first: 5) {
        data {
            nim
            nama
        }
    }
}
GQL;

        $response = $this->postJson('/graphql', ['query' => $query]);

        $response->assertOk()
            ->assertJsonCount(3, 'data.mahasiswas.data');

        $first = $response->json('data.mahasiswas.data.0');
        $this->assertSame(['nim', 'nama'], array_keys($first));
        $this->assertArrayNotHasKey('id', $first);
        $this->assertArrayNotHasKey('angkatan', $first);
        $this->assertArrayNotHasKey('jurusan', $first);
    }

    public function test_query_filter_angkatan_dan_jurusan(): void
    {
        $this->seedSampleData();

        $byAngkatan = $this->postJson('/graphql', [
            'query' => <<<'GQL'
query MahasiswaAngkatan2023 {
    mahasiswas(angkatan: 2023, first: 10) {
        data {
            nim
            nama
            angkatan
            jurusan
        }
        paginatorInfo { total }
    }
}
GQL,
        ]);

        $byAngkatan->assertOk()
            ->assertJsonPath('data.mahasiswas.paginatorInfo.total', 2)
            ->assertJsonCount(2, 'data.mahasiswas.data');

        foreach ($byAngkatan->json('data.mahasiswas.data') as $row) {
            $this->assertSame(2023, $row['angkatan']);
        }

        $byJurusan = $this->postJson('/graphql', [
            'query' => <<<'GQL'
query MahasiswaTeknologiInformasi {
    mahasiswas(jurusan: "Teknologi Informasi", first: 10) {
        data { nim nama angkatan }
    }
}
GQL,
        ]);

        $byJurusan->assertOk()
            ->assertJsonCount(2, 'data.mahasiswas.data');
    }

    public function test_query_detail_mahasiswa_dengan_variable(): void
    {
        $mahasiswa = Mahasiswa::create([
            'nim' => '230001',
            'nama' => 'Ayu Lestari',
            'angkatan' => 2023,
            'jurusan' => 'Teknologi Informasi',
        ]);

        $response = $this->postJson('/graphql', [
            'query' => <<<'GQL'
query DetailMahasiswa($id: ID!) {
    mahasiswa(id: $id) {
        id
        nim
        nama
        angkatan
        jurusan
    }
}
GQL,
            'variables' => ['id' => $mahasiswa->id],
        ]);

        $response->assertOk()
            ->assertJsonPath('data.mahasiswa.id', (string) $mahasiswa->id)
            ->assertJsonPath('data.mahasiswa.nim', '230001')
            ->assertJsonPath('data.mahasiswa.nama', 'Ayu Lestari')
            ->assertJsonPath('data.mahasiswa.angkatan', 2023)
            ->assertJsonPath('data.mahasiswa.jurusan', 'Teknologi Informasi');
    }

    public function test_mutation_create_update_dan_delete_mahasiswa(): void
    {
        // Create
        $create = $this->postJson('/graphql', [
            'query' => <<<'GQL'
mutation TambahMahasiswa($input: CreateMahasiswaInput!) {
    createMahasiswa(input: $input) {
        id
        nim
        nama
        angkatan
        jurusan
    }
}
GQL,
            'variables' => [
                'input' => [
                    'nim' => '230002',
                    'nama' => 'Made Pratama',
                    'angkatan' => 2023,
                    'jurusan' => 'Teknologi Informasi',
                ],
            ],
        ]);

        $create->assertOk()
            ->assertJsonPath('data.createMahasiswa.nim', '230002')
            ->assertJsonPath('data.createMahasiswa.nama', 'Made Pratama');

        $createdId = $create->json('data.createMahasiswa.id');
        $this->assertDatabaseHas('mahasiswas', [
            'id' => $createdId,
            'nim' => '230002',
            'nama' => 'Made Pratama',
        ]);

        // Update
        $update = $this->postJson('/graphql', [
            'query' => <<<'GQL'
mutation UbahMahasiswa($input: UpdateMahasiswaInput!) {
    updateMahasiswa(input: $input) {
        id
        nim
        nama
        jurusan
    }
}
GQL,
            'variables' => [
                'input' => [
                    'id' => $createdId,
                    'nama' => 'Made Pratama Wijaya',
                    'jurusan' => 'Teknologi Informasi',
                ],
            ],
        ]);

        $update->assertOk()
            ->assertJsonPath('data.updateMahasiswa.id', $createdId)
            ->assertJsonPath('data.updateMahasiswa.nama', 'Made Pratama Wijaya');

        $this->assertDatabaseHas('mahasiswas', [
            'id' => $createdId,
            'nama' => 'Made Pratama Wijaya',
        ]);

        // Delete
        $delete = $this->postJson('/graphql', [
            'query' => <<<'GQL'
mutation HapusMahasiswa($id: ID!) {
    deleteMahasiswa(id: $id) {
        id
        nim
        nama
    }
}
GQL,
            'variables' => ['id' => $createdId],
        ]);

        $delete->assertOk()
            ->assertJsonPath('data.deleteMahasiswa.id', $createdId)
            ->assertJsonPath('data.deleteMahasiswa.nim', '230002');

        $this->assertDatabaseMissing('mahasiswas', ['id' => $createdId]);
    }

    public function test_validation_errors_nim_ganda_nama_terlalu_panjang_dan_angkatan_tidak_logis(): void
    {
        Mahasiswa::create([
            'nim' => '230001',
            'nama' => 'Ayu Lestari',
            'angkatan' => 2023,
            'jurusan' => 'Teknologi Informasi',
        ]);

        $mutation = <<<'GQL'
mutation TambahMahasiswa($input: CreateMahasiswaInput!) {
    createMahasiswa(input: $input) {
        id
        nim
        nama
        angkatan
        jurusan
    }
}
GQL;

        // 1. NIM ganda (unique)
        $dupNim = $this->postJson('/graphql', [
            'query' => $mutation,
            'variables' => [
                'input' => [
                    'nim' => '230001',
                    'nama' => 'Duplikat NIM',
                    'angkatan' => 2023,
                    'jurusan' => 'Teknologi Informasi',
                ],
            ],
        ]);

        $dupNim->assertOk()
            ->assertJsonStructure([
                'errors' => [
                    ['message', 'extensions' => ['validation']],
                ],
            ]);
        $dupValidation = $dupNim->json('errors.0.extensions.validation');
        $this->assertNotEmpty($dupValidation['nim'] ?? $dupValidation['input.nim'] ?? null);

        // 2. Nama > 100 karakter (max)
        $longName = $this->postJson('/graphql', [
            'query' => $mutation,
            'variables' => [
                'input' => [
                    'nim' => '230099',
                    'nama' => str_repeat('A', 105),
                    'angkatan' => 2023,
                    'jurusan' => 'Teknologi Informasi',
                ],
            ],
        ]);

        $longName->assertOk()
            ->assertJsonStructure([
                'errors' => [
                    ['message', 'extensions' => ['validation']],
                ],
            ]);
        $maxValidation = $longName->json('errors.0.extensions.validation');
        $this->assertNotEmpty($maxValidation['nama'] ?? $maxValidation['input.nama'] ?? null);

        // 3. Angkatan tidak logis (1999, min:2000)
        $badYear = $this->postJson('/graphql', [
            'query' => $mutation,
            'variables' => [
                'input' => [
                    'nim' => '230098',
                    'nama' => 'Angkatan Lama',
                    'angkatan' => 1999,
                    'jurusan' => 'Teknologi Informasi',
                ],
            ],
        ]);

        $badYear->assertOk()
            ->assertJsonStructure([
                'errors' => [
                    ['message', 'extensions' => ['validation']],
                ],
            ]);
        $minValidation = $badYear->json('errors.0.extensions.validation');
        $this->assertNotEmpty($minValidation['angkatan'] ?? $minValidation['input.angkatan'] ?? null);

        $this->assertDatabaseCount('mahasiswas', 1);
    }
}
