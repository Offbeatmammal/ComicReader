<?php

declare(strict_types=1);

namespace ComicReader;

/** What a page is. Only Story pages belong to episodes. */
enum PageKind: string
{
    case Story = 'story';
    case Cover = 'cover';
    case Editorial = 'editorial';
    case Ad = 'ad';
    case Promo = 'promo';
    case Pinup = 'pinup';
    case Text = 'text';
    case Scanner = 'scanner';
    case Junk = 'junk';
    case Nonstory = 'nonstory';

    /** What an editor can mark a page as instead of story, with the words shown for each. */
    public static function labels(): array
    {
        return ['ad' => 'Advert', 'editorial' => 'Editorial or letters', 'promo' => 'Next-issue promo', 'pinup' => 'Pin-up',
            'text' => 'Text feature', 'cover' => 'Cover', 'scanner' => 'Scanner page', 'nonstory' => 'Other'];
    }

    /** Unknown kinds from the index become Nonstory rather than failing the import. */
    public static function fromIndex(?string $kind): self
    {
        return self::tryFrom((string) $kind) ?? self::Nonstory;
    }
}
