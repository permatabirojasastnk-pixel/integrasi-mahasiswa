<?php

namespace Database\Seeders;

use App\Models\Mahasiswa;
use Illuminate\Database\Seeder;

class MahasiswaSeeder extends Seeder
{
    /**
     * Seed sample mahasiswa records for testing filter and pagination.
     */
    public function run(): void
    {
        $items = [
            [
                'nim' => '230001',
                'nama' => 'Ayu Lestari',
                'angkatan' => 2023,
                'jurusan' => 'Teknologi Informasi',
            ],
            [
                'nim' => '230002',
                'nama' => 'Made Pratama',
                'angkatan' => 2023,
                'jurusan' => 'Teknologi Informasi',
            ],
            [
                'nim' => '230003',
                'nama' => 'Komang Wijaya',
                'angkatan' => 2023,
                'jurusan' => 'Teknik Elektro',
            ],
            [
                'nim' => '240001',
                'nama' => 'Putu Sari',
                'angkatan' => 2024,
                'jurusan' => 'Teknologi Informasi',
            ],
            [
                'nim' => '240002',
                'nama' => 'Kadek Bagus',
                'angkatan' => 2024,
                'jurusan' => 'Akuntansi',
            ],
        ];

        foreach ($items as $item) {
            Mahasiswa::updateOrCreate(
                ['nim' => $item['nim']],
                $item,
            );
        }
    }
}
