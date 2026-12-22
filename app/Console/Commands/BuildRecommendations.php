<?php

namespace App\Console\Commands;

use App\Services\Recommend\AssociationMiner;
use App\Services\Recommend\Catalog;
use App\Services\Recommend\Popularity;
use Illuminate\Console\Command;

class BuildRecommendations extends Command
{
    protected $signature = 'recommend:build
        {--min-count=2 : Minimal jumlah pembeli yang sama agar sebuah pasangan dianggap pola (support count)}
        {--min-confidence=0.05 : Minimal confidence aturan A → B}';

    protected $description = 'Hitung ulang aturan "Sering dibeli bersama" (Apriori) dan skor popularitas';

    public function handle(AssociationMiner $miner, Popularity $popularity): int
    {
        Catalog::forget();

        $mined = $miner->rebuild((int) $this->option('min-count'), (float) $this->option('min-confidence'));
        $this->info(sprintf(
            'Apriori: %d pembeli, %d pasangan sering, %d paket 3 item, %d aturan disimpan.',
            $mined['n'], count($mined['pairs']), count($mined['triples']), count($mined['rules'])
        ));

        $rows = $popularity->rebuild();
        $this->info(sprintf('Popularitas: %d item dinilai (half-life %d hari).', count($rows), Popularity::HALF_LIFE_DAYS));

        return self::SUCCESS;
    }
}
