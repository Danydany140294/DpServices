<?php

namespace App\Service\Google;

use App\Entity\Property;
use App\Repository\PropertyRepository;

/**
 * Décision 12 : un événement Google ne devient une mission que si le logement
 * est identifié sans ambiguïté :
 *  1. le nom d'un logement figure dans le titre (si plusieurs noms figurent,
 *     on garde le plus précis — « Villa Rose » l'emporte sur « Villa » — et
 *     s'il reste plusieurs candidats, c'est ambigu) ;
 *  2. sinon, le prénom d'un propriétaire figure dans le titre, ce prénom
 *     n'est porté que par un seul propriétaire, et celui-ci n'a qu'un logement.
 * Sinon l'événement est « non associé » et affiché dans l'écran de diagnostic.
 */
final class PropertyMatcher
{
    public function __construct(private readonly PropertyRepository $properties)
    {
    }

    /**
     * @return array{property: ?Property, reason: string}
     */
    public function match(string $summary): array
    {
        $text = self::normalize($summary);
        if ('' === $text) {
            return ['property' => null, 'reason' => 'Titre vide'];
        }

        $all = $this->properties->findAll();

        // 1. Nom du logement
        $byName = [];
        foreach ($all as $property) {
            $name = self::normalize((string) $property->getName());
            if ('' !== $name && self::containsWords($text, $name)) {
                $byName[] = [$name, $property];
            }
        }
        if ([] !== $byName) {
            // Retire les noms inclus dans un nom plus long également trouvé.
            $kept = array_values(array_filter($byName, static function (array $candidate) use ($byName): bool {
                foreach ($byName as $other) {
                    if ($other[0] !== $candidate[0] && self::containsWords($other[0], $candidate[0])) {
                        return false;
                    }
                }

                return true;
            }));
            if (1 === count($kept)) {
                return ['property' => $kept[0][1], 'reason' => 'Nom du logement'];
            }

            return ['property' => null, 'reason' => sprintf('Ambigu : plusieurs logements correspondent (%s)', implode(', ', array_map(static fn (array $c) => $c[1]->getName(), $kept)))];
        }

        // 2. Prénom d'un propriétaire unique n'ayant qu'un logement
        $owners = [];
        foreach ($all as $property) {
            $owner = $property->getOwner();
            if (null !== $owner) {
                $owners[$owner->getId()] ??= ['owner' => $owner, 'properties' => []];
                $owners[$owner->getId()]['properties'][] = $property;
            }
        }
        $firstnameCount = [];
        foreach ($owners as $entry) {
            $first = self::normalize((string) $entry['owner']->getFirstname());
            if ('' !== $first) {
                $firstnameCount[$first] = ($firstnameCount[$first] ?? 0) + 1;
            }
        }
        $candidates = [];
        foreach ($owners as $entry) {
            $first = self::normalize((string) $entry['owner']->getFirstname());
            if ('' !== $first && self::containsWords($text, $first)) {
                $candidates[] = $entry + ['first' => $first];
            }
        }
        $distinctFirstnames = array_unique(array_column($candidates, 'first'));
        if (1 === count($distinctFirstnames)) {
            $entry = $candidates[0];
            if ($firstnameCount[$entry['first']] > 1) {
                return ['property' => null, 'reason' => sprintf('Ambigu : plusieurs propriétaires se prénomment « %s »', $entry['owner']->getFirstname())];
            }
            if (1 !== count($entry['properties'])) {
                return ['property' => null, 'reason' => sprintf('Ambigu : %s a %d logements, précisez le nom du logement', $entry['owner']->getFirstname(), count($entry['properties']))];
            }

            return ['property' => $entry['properties'][0], 'reason' => 'Prénom du propriétaire (logement unique)'];
        }
        if (count($distinctFirstnames) > 1) {
            return ['property' => null, 'reason' => 'Ambigu : plusieurs prénoms de propriétaires dans le titre'];
        }

        return ['property' => null, 'reason' => 'Aucun logement ni propriétaire reconnu dans le titre'];
    }

    public static function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $ascii = function_exists('transliterator_transliterate')
            ? (string) transliterator_transliterate('Any-Latin; Latin-ASCII', $value)
            : (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        $ascii = (string) preg_replace('/[^a-z0-9]+/', ' ', $ascii);

        return trim($ascii);
    }

    private static function containsWords(string $haystack, string $needle): bool
    {
        return str_contains(' '.$haystack.' ', ' '.$needle.' ');
    }
}
