<?php

namespace App\NativeComponents\Concerns;

use App\Support\RequestButtons;
use Illuminate\View\View;
use Native\Mobile\Edge\Element;

trait HasRequestButtons
{
    private ?RequestButtons $buttons = null;

    // A busy button already shows progress. Keep that screen in place
    // until the router can animate the destination over it in one step.
    public function publishPlaceholder(): void
    {
        if (! $this->data('fromButton')) {
            parent::publishPlaceholder();
        }
    }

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
