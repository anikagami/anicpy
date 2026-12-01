<?php

test('shows the label and the value with a button that copies it', function () {
    $this->blade('<x-copy-field label="App Name">Anicpy</x-copy-field>')
        ->assertSee('App Name')
        ->assertSee('Anicpy')
        ->assertSeeHtml('data-test="copy-button"')
        ->assertSeeHtml('aria-label="Copy App Name"');
});

test('leaves out the copy button for a value that is only shown', function () {
    $this->blade('<x-copy-field label="App Type" :copyable="false">other</x-copy-field>')
        ->assertSee('App Type')
        ->assertSee('other')
        ->assertDontSeeHtml('data-test="copy-button"');
});

test('shows the hint under the value when there is one', function () {
    $this->blade('<x-copy-field label="Homepage URL" hint="It can stay as it is.">http://127.0.0.1:8000/</x-copy-field>')
        ->assertSeeInOrder(['Homepage URL', 'http://127.0.0.1:8000/', 'It can stay as it is.']);
});
