<?php

namespace App\NativeComponents\Concerns;

use App\Support\RequestButtons;
use Illuminate\View\View;
use Native\Mobile\Edge\Element;

trait HasRequestButtons
{
    private ?RequestButtons $buttons = null;

    protected function fromView(View $view): Element
    {
        $this->buttons ??= new RequestButtons;
        $this->buttons->beginFrame();

        return parent::fromView($view->with('buttons', $this->buttons));
    }

    public function requestButton(int $id): void
    {
        $this->buttons?->start($this, $id);
    }
}
