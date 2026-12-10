<?php

namespace App\Service\Wiki;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Source unique du manuel ; aucune lecture ou écriture de données de jeu. */
final class WikiManual
{
    private const PREVIEW_LENGTH = 160;

    /** @var list<array<string,mixed>>|null */
    private ?array $sections = null;

    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDirectory,
        private readonly CatalogueReference $catalogueReference,
    ) {}

    /** @return list<array{id:string,title:string,part:string,preview?:string}> */
    public function chapters(bool $withPreviews = false): array
    {
        return array_map(static function (array $section) use ($withPreviews): array {
            $chapter = [
                'id' => $section['id'],
                'title' => $section['title'],
                'part' => $section['part'],
            ];

            // Seul l’accueil reçoit un extrait borné, sans transmettre les corps des chapitres.
            if ($withPreviews) {
                $paragraph = $section['paragraphs'][0] ?? '';
                $chapter['preview'] = mb_substr($paragraph, 0, self::PREVIEW_LENGTH);
                if (mb_strlen($paragraph) > self::PREVIEW_LENGTH) {
                    $chapter['preview'] .= '…';
                }
            }
            return $chapter;
        }, $this->sections());
    }

    /** @return array<string,mixed>|null */
    public function chapter(string $id): ?array
    {
        foreach ($this->sections() as $section) {
            if ($section['id'] === $id) return $this->catalogueReference->enrich($section);
        }
        return null;
    }

    /** @return list<array{id:string,title:string,part:string,excerpt:string}> */
    public function search(string $query): array
    {
        if ($query === '') return [];
        $results = [];
        foreach ($this->sections() as $section) {
            $section = $this->catalogueReference->enrich($section);
            // Conserver le périmètre de recherche historique, y compris les calculs repliés et les identifiants.
            if (mb_stripos(json_encode($section, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $query) === false) continue;
            $texts = [$section['title'], ...$section['paragraphs'], ...($section['steps'] ?? [])];
            foreach ($section['calculations'] ?? [] as $calculation) {
                $texts = [...$texts, $calculation['title'], $calculation['explanation'], $calculation['formula'], ...$calculation['variables'], $calculation['example']];
            }
            $text = $section['paragraphs'][0] ?? $section['title'];
            foreach ($texts as $candidate) {
                if (mb_stripos($candidate, $query) !== false) { $text = $candidate; break; }
            }
            $position = mb_stripos($text, $query);
            $start = max(0, ($position === false ? 0 : $position) - 60);
            $excerpt = ($start > 0 ? '…' : '').mb_substr($text, $start, 240).(mb_strlen($text) > $start + 240 ? '…' : '');
            $results[] = ['id'=>$section['id'], 'title'=>$section['title'], 'part'=>$section['part'], 'excerpt'=>$excerpt];
        }
        return $results;
    }

    /** @return array{referenceTitle:string,referenceIntro:string,referenceBlocks:list<array{title:string,text:string}>}|null */
    public function reference(string $source): ?array
    {
        // L’identifiant public ne devient jamais un chemin de fichier fourni par le visiteur.
        $reference = match ($source) {
            'regles' => ['REGLES.md', 'Règles de référence'],
            'decisions' => ['DECISIONS.md', 'Décisions du projet'],
            'editeurs' => ['EDITEURS_ADMIN.md', 'Guide des éditeurs'],
            default => null,
        };
        if ($reference === null) {
            return null;
        }
        [$file, $title] = $reference;
        $parts = preg_split('/^(## .+)$/m', $this->read($file), -1, PREG_SPLIT_DELIM_CAPTURE);
        $intro = array_shift($parts);
        $blocks = [];
        for ($index = 0; $index < count($parts); $index += 2) {
            $blocks[] = ['title'=>substr($parts[$index], 3), 'text'=>$parts[$index + 1] ?? ''];
        }
        return [
            'referenceTitle'=>$title,
            'referenceIntro'=>$intro, 'referenceBlocks'=>$blocks,
        ];
    }

    /** @return list<array<string,mixed>> */
    private function sections(): array
    {
        // Le fichier de référence fini reste unique ; seules les données de la page demandée vont au template.
        return $this->sections ??= json_decode($this->read('wiki.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private function read(string $file): string
    {
        $text = file_get_contents(dirname($this->projectDirectory).'/docs/'.$file);
        if ($text === false) throw new \RuntimeException('Le document du wiki ne peut pas être lu.');
        return $text;
    }
}
