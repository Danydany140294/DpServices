<?php

namespace App\Twig;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Lot 2 : une seule famille d'icônes (assets/icons/*.svg), insérée en SVG dans la page.
 * Aucun appel extérieur, aucune police d'icônes. Les icônes sont décoratives
 * (aria-hidden) : le texte à côté, ou l'aria-label du bouton, porte le sens.
 */
final class IconExtension extends AbstractExtension
{
    /** @var array<string, string> */
    private array $cache = [];

    public function __construct(
        #[Autowire('%kernel.project_dir%/assets/icons')]
        private readonly string $directory,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('icon', $this->icon(...), ['is_safe' => ['html']])];
    }

    public function icon(string $name, string $class = ''): string
    {
        if (!preg_match('/^[a-z0-9-]+$/', $name)) {
            throw new \InvalidArgumentException('Nom d\'icône invalide.');
        }
        if (!isset($this->cache[$name])) {
            $file = $this->directory.'/'.$name.'.svg';
            if (!is_file($file)) {
                throw new \InvalidArgumentException(sprintf('Icône « %s » absente de assets/icons.', $name));
            }
            $svg = (string) file_get_contents($file);
            // Le contenu (tracés) seulement : les attributs viennent de la classe .i.
            $this->cache[$name] = preg_replace('{^\s*<svg[^>]*>|</svg>\s*$}', '', $svg) ?? '';
        }
        $classes = trim('i '.$class);

        return sprintf('<svg class="%s" viewBox="0 0 24 24" aria-hidden="true" focusable="false">%s</svg>', htmlspecialchars($classes, \ENT_QUOTES), $this->cache[$name]);
    }
}
