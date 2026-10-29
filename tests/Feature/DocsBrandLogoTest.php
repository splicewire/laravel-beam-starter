<?php

namespace Tests\Feature;

use Splicewire\Beam\Brand\Brand;
use Tests\TestCase;

/*
 * ticket 02 (logos): the packaged docs header (@splicewire/beam-docs + @splicewire/beam-ux DocsHeader) draws a product
 * mark through this install's brand when brand.logo is set. The Beam starter is a single-product install, so it declares
 * one brand in config/beam/brand.php and the header resolves it through Brand::for() (forProduct(null), and forProduct of
 * the docs product falls back to it). The brand must carry a committed logo so a fresh install draws a mark, not text
 * only. A pure read of what the docs header resolves (config, no database — this class does not use RefreshDatabase).
 */
class DocsBrandLogoTest extends TestCase
{
    public function test_the_beam_starter_brand_carries_a_committed_logo_mark(): void
    {
        $this->assertNotNull(Brand::forProduct(null)->logo);
        $this->assertNotNull(Brand::forProduct('beam')->logo);
    }
}
