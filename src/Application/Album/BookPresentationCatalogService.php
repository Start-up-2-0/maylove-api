<?php

declare(strict_types=1);

namespace App\Application\Album;

use App\Domain\Album\BookPresentation;

final class BookPresentationCatalogService
{
    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $canonical = [
            BookPresentation::ClassicPhotobook,
            BookPresentation::WeddingBook,
            BookPresentation::FamilyMemories,
            BookPresentation::PolaroidMemories,
            BookPresentation::Scrapbook,
            BookPresentation::TravelJournal,
            BookPresentation::MagazineStyle,
            BookPresentation::LuxuryAlbum,
            BookPresentation::Timeline,
        ];

        return array_map(
            fn (BookPresentation $presentation) => [
                'id' => $presentation->value,
                'name' => $presentation->label(),
                'description' => $this->descriptionFor($presentation),
                'tier' => $presentation->isPremium() ? 'premium' : 'standard',
                'available' => !$presentation->isPremium(),
                'price_cents' => $presentation->isPremium() ? null : 0,
            ],
            $canonical,
        );
    }

    private function descriptionFor(BookPresentation $presentation): string
    {
        return match ($presentation) {
            BookPresentation::ClassicPhotobook => 'Minimalista e elegante. Tipografia refinada, margens generosas e fotos em destaque.',
            BookPresentation::WeddingBook => 'Romântico e sofisticado. Composições assimétricas para histórias de casamento.',
            BookPresentation::FamilyMemories => 'Álbum de família acolhedor. Páginas quentes com espaço para relatos e datas.',
            BookPresentation::PolaroidMemories => 'Molduras instantâneas com anotações manuscritas na margem branca.',
            BookPresentation::Scrapbook => 'Papéis texturizados, fitas e elementos artesanais com charme handmade.',
            BookPresentation::TravelJournal => 'Diário de viagem editorial. Datas e relatos por destino.',
            BookPresentation::MagazineStyle => 'Layout editorial ousado. Tipografia forte e fotos em múltiplas proporções.',
            BookPresentation::LuxuryAlbum => 'Acabamento premium. Imagens grandes, pouco texto e muito espaço em branco.',
            BookPresentation::Timeline => 'Momentos em ordem cronológica com rolagem vertical contínua.',
            BookPresentation::FamilyAlbum => 'Álbum de família acolhedor. Páginas quentes com espaço para relatos e datas.',
            BookPresentation::Polaroid => 'Molduras instantâneas com anotações manuscritas na margem branca.',
            BookPresentation::MemoryNotebook => 'Diário de viagem editorial. Datas e relatos por destino.',
            BookPresentation::RomanticBook => 'Romântico e sofisticado. Composições assimétricas para histórias de casamento.',
            BookPresentation::PhotoMagazine => 'Layout editorial ousado. Tipografia forte e fotos em múltiplas proporções.',
        };
    }
}
