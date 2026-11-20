<?php

namespace App\Filament\Pages;

use Filament\Pages\Page;

class Workspace extends Page
{
    protected static string $layout = 'filament-panels::components.layout.base';

    protected string $view = 'filament.pages.workspace';

    protected static ?string $title = 'Overzicht';

    protected static ?string $navigationLabel = 'Servers & deployments';

    protected static ?string $slug = 'workspace';

    public function getHeading(): string
    {
        return 'One place to oversee it all.';
    }
}
