<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\SupportTicket\Models\SupportCategory;
use App\Domain\SupportTicket\Models\SupportDepartment;
use App\Domain\SupportTicket\Models\SupportSavedReply;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Saved replies: an agent's own, the team's shared ones kept by whoever runs
 * support settings, and both offered in a ticket's reply box.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->agent = testPlatformStaff(PlatformRole::OrderManager);
    $this->colleague = testPlatformStaff(PlatformRole::OrderManager);
    $this->manager = testPlatformStaff(PlatformRole::Admin);

    $operations = SupportDepartment::query()->where('key', 'operations')->firstOrFail();
    $operations->members()->attach([$this->agent->id, $this->colleague->id]);
});

function savedReplyTicket(): SupportTicket
{
    $partner = testBusinessAccount()->owner;

    test()->actingAs($partner)->post(route('support.store'), [
        'category' => SupportCategory::query()->where('key', 'orders_delivery')->value('public_id'),
        'subject' => 'Parcel is late',
        'description' => 'A long enough description of what is wrong here.',
    ])->assertSessionHasNoErrors();

    return SupportTicket::query()->latest('id')->firstOrFail();
}

function savedReplyFor(User $agent, string $shortcut, string $scope = 'mine'): SupportSavedReply
{
    test()->actingAs($agent)->post(route('admin.support.saved-replies.store'), [
        'title' => 'Greeting '.$shortcut,
        'shortcut' => $shortcut,
        'body' => 'Hello {owner}, about {ticket}.',
        'scope' => $scope,
    ])->assertSessionHasNoErrors();

    return SupportSavedReply::query()->where('shortcut', $shortcut)->latest('id')->firstOrFail();
}

it('lets an agent keep their own saved replies, seen by nobody else', function () {
    $mine = savedReplyFor($this->agent, 'greet');

    expect($mine->user_id)->toBe($this->agent->id);

    $this->actingAs($this->agent)->get(route('admin.support.saved-replies.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/support/saved-replies')
            ->has('mine', 1)
            ->where('mine.0.shortcut', 'greet')
            ->has('team', 0));

    $this->actingAs($this->colleague)->get(route('admin.support.saved-replies.index'))
        ->assertInertia(fn (Assert $page) => $page->has('mine', 0)->has('team', 0));

    $this->actingAs($this->colleague)
        ->put(route('admin.support.saved-replies.update', $mine->public_id), ['title' => 'Mine now', 'shortcut' => 'greet', 'body' => 'x'])
        ->assertNotFound();
});

it('shares a team reply with every agent, kept only by whoever runs support settings', function () {
    $this->actingAs($this->agent)->post(route('admin.support.saved-replies.store'), [
        'title' => 'Team', 'shortcut' => 'team', 'body' => 'Hello', 'scope' => 'team',
    ])->assertForbidden();

    $team = savedReplyFor($this->manager, 'refund', 'team');

    expect($team->user_id)->toBeNull();

    $this->actingAs($this->agent)->get(route('admin.support.saved-replies.index'))
        ->assertInertia(fn (Assert $page) => $page->has('team', 1)->where('team.0.team', true));

    $this->actingAs($this->agent)
        ->put(route('admin.support.saved-replies.update', $team->public_id), ['title' => 'Changed', 'shortcut' => 'refund', 'body' => 'x'])
        ->assertForbidden();
    $this->actingAs($this->agent)
        ->delete(route('admin.support.saved-replies.destroy', $team->public_id))
        ->assertForbidden();

    $this->actingAs($this->manager)
        ->put(route('admin.support.saved-replies.update', $team->public_id), ['title' => 'Refund status', 'shortcut' => 'refund', 'body' => 'Your refund is on its way.'])
        ->assertSessionHasNoErrors();

    expect($team->refresh()->title)->toBe('Refund status');
});

it('keeps shortcuts unique within each list, and in the shape "/" can type', function () {
    savedReplyFor($this->agent, 'greet');

    $this->actingAs($this->agent)->post(route('admin.support.saved-replies.store'), [
        'title' => 'Again', 'shortcut' => 'greet', 'body' => 'x',
    ])->assertSessionHasErrors('shortcut');

    // Another agent may use the same shortcut for their own.
    savedReplyFor($this->colleague, 'greet');

    $this->actingAs($this->agent)->post(route('admin.support.saved-replies.store'), [
        'title' => 'Bad', 'shortcut' => 'Hello There', 'body' => 'x',
    ])->assertSessionHasErrors('shortcut');
});

it('offers the team\'s replies and the agent\'s own in a ticket\'s reply box', function () {
    savedReplyFor($this->manager, 'refund', 'team');
    savedReplyFor($this->agent, 'greet');
    savedReplyFor($this->colleague, 'theirs');
    $ticket = savedReplyTicket();

    $this->actingAs($this->agent)->get(route('admin.support.show', $ticket->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('saved_replies', 2)
            ->where('saved_replies', fn ($replies) => collect($replies)->pluck('shortcut')->sort()->values()->all() === ['greet', 'refund'])
            ->where('me_name', $this->agent->name));
});

it('lets an agent delete their own', function () {
    $mine = savedReplyFor($this->agent, 'greet');

    $this->actingAs($this->agent)->delete(route('admin.support.saved-replies.destroy', $mine->public_id))->assertSessionHasNoErrors();

    expect(SupportSavedReply::query()->count())->toBe(0);
});

it('is closed to staff who do not answer tickets and to partners', function () {
    $this->actingAs(testPlatformStaff(PlatformRole::SmsManager))->get(route('admin.support.saved-replies.index'))->assertForbidden();
    $this->actingAs(testBusinessAccount()->owner)->get(route('admin.support.saved-replies.index'))->assertForbidden();
});
