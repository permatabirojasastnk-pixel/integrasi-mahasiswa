<?php

namespace Database\Seeders;

use App\Models\MembershipPlan;
use Illuminate\Database\Seeder;

class MembershipPlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'nama' => 'Basic',
                'harga' => 10000,
                'durasi_hari' => 30,
            ],
            [
                'nama' => 'Premium',
                'harga' => 20000,
                'durasi_hari' => 30,
            ],
        ];

        foreach ($plans as $plan) {
            MembershipPlan::updateOrCreate(
                ['nama' => $plan['nama']],
                $plan,
            );
        }
    }
}
