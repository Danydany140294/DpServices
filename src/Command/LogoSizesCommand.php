<?php

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Lot 2 : le logo (public/assets/images/logologo.png, 1536 × 1024 px, hors de Git) était réduit à 40 px
 * par le navigateur : il paraissait pixelisé. Cette commande découpe l'ovale UNE fois, sans changer le
 * dessin, et l'enregistre en 3 tailles nettes (1x, 2x et 3x pour les écrans haute définition), à côté
 * du fichier d'origine. À relancer si le logo change (aussi sur le serveur).
 */
#[AsCommand(name: 'app:logo:tailles', description: 'Crée les tailles nettes du logo ovale (1x, 2x, 3x).')]
final class LogoSizesCommand extends Command
{
    /** Hauteurs produites, en pixels (le logo s'affiche entre 36 et 72 px de haut). */
    public const HAUTEURS = [80, 160, 240];

    /** Ovale dans l'image d'origine (mêmes valeurs que l'ancien recadrage CSS : 205 %, 50 % 46,6 %, ellipse 48 % × 46 %). */
    private const DECOUPE = ['x' => 393.4, 'y' => 274.2, 'l' => 749.3, 'h' => 435.6, 'rx' => 0.48, 'ry' => 0.46];

    public function __construct(
        #[Autowire('%kernel.project_dir%/public/assets/images')]
        private readonly string $dossier,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $source = $this->dossier.'/logologo.png';
        if (!is_file($source)) {
            $io->error('Logo introuvable : '.$source);

            return Command::FAILURE;
        }
        $image = imagecreatefrompng($source);
        if (false === $image) {
            $io->error('Logo illisible.');

            return Command::FAILURE;
        }
        $d = self::DECOUPE;
        $ratio = $d['l'] / $d['h'];
        foreach (self::HAUTEURS as $h) {
            $l = (int) round($h * $ratio);
            // Réduction en deux temps (×4 puis taille finale) : bords lisses, aucun crénelage.
            $grand = imagecreatetruecolor($l * 4, $h * 4);
            imagealphablending($grand, false);
            imagesavealpha($grand, true);
            imagefill($grand, 0, 0, imagecolorallocatealpha($grand, 0, 0, 0, 127));
            imagecopyresampled($grand, $image, 0, 0, (int) round($d['x']), (int) round($d['y']), $l * 4, $h * 4, (int) round($d['l']), (int) round($d['h']));
            // Masque ovale : tout ce qui est hors de l'ellipse devient transparent.
            $cx = $l * 2;
            $cy = $h * 2;
            $ax = $d['rx'] * $l * 4;
            $ay = $d['ry'] * $h * 4;
            $transparent = imagecolorallocatealpha($grand, 0, 0, 0, 127);
            for ($y = 0; $y < $h * 4; ++$y) {
                $dy = ($y + .5 - $cy) / $ay;
                $reste = 1 - $dy * $dy;
                if ($reste <= 0) {
                    imageline($grand, 0, $y, $l * 4 - 1, $y, $transparent);
                    continue;
                }
                $demi = (int) floor($ax * sqrt($reste));
                if ($cx - $demi > 0) {
                    imageline($grand, 0, $y, (int) ($cx - $demi) - 1, $y, $transparent);
                }
                if ($cx + $demi < $l * 4) {
                    imageline($grand, (int) ($cx + $demi), $y, $l * 4 - 1, $y, $transparent);
                }
            }
            $final = imagecreatetruecolor($l, $h);
            imagealphablending($final, false);
            imagesavealpha($final, true);
            imagefill($final, 0, 0, imagecolorallocatealpha($final, 0, 0, 0, 127));
            imagecopyresampled($final, $grand, 0, 0, 0, 0, $l, $h, $l * 4, $h * 4);
            $cible = $this->dossier.'/logo-ovale-'.$h.'.png';
            imagepng($final, $cible, 9);
            $io->writeln(\sprintf('%s : %d × %d px, %d Ko', basename($cible), $l, $h, (int) ceil(filesize($cible) / 1024)));
        }

        $io->success('Tailles du logo créées.');

        return Command::SUCCESS;
    }
}
