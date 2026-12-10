<?php

test('sends the home address to the sign-in screen, which is the landing page', function () {
    $this->get(route('home'))->assertRedirect(route('login'));

    $this->get(route('login'))->assertOk();
});
