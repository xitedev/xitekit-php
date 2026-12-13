<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Xite\Xitekit\Core\Notifications\NotificationSettings;
use Xite\Xitekit\Core\Notifications\NotificationsPage;
use Xite\Xitekit\Laravel\Http\Middleware\RunChannels;
use Xite\Xitekit\Laravel\Notifications;

function inboxRequest(string $query = '', int|string|null $user = 7): Request
{
    $request = Request::create('/_xk/notifications'.($query === '' ? '' : '?'.$query));
    $request->setUserResolver(fn () => $user === null ? null : new GenericUser(['id' => $user]));

    return $request;
}

it('reads the asked page and refuses every other form with a bare 400 (D156)', function (): void {
    expect(Notifications::page(inboxRequest()))->toBe(1)
        ->and(Notifications::page(inboxRequest('page=3')))->toBe(3);
    foreach (['page=0', 'page=02', 'page=two', 'page=', 'page=-1', 'page=1&page=2'] as $query) {
        try {
            Notifications::page(inboxRequest($query));
            $this->fail("{$query} was read");
        } catch (HttpResponseException $refused) {
            expect($refused->getResponse()->getStatusCode())->toBe(400)
                ->and($refused->getResponse()->getContent())->toBe('')
                ->and($refused->getResponse()->headers->get('Cache-Control'))->toBe('no-store');
        }
    }
});

it('answers a page with exactly no-store', function (): void {
    $answer = Notifications::answer(NotificationsPage::make(0));
    expect($answer->headers->get('Cache-Control'))->toBe('no-store')
        ->and(json_decode((string) $answer->getContent(), true))->toMatchArray(['items' => [], 'unreadCount' => 0]);
});

it('names and authorizes only the actor\'s own channel (D137)', function (): void {
    expect(Notifications::channelOf('7'))->toBe('private-xk.notifications.7')
        ->and(Notifications::settingsFor(NotificationSettings::make(), 'admin-7')->toArray())->toBe(['channel' => 'private-xk.notifications.admin-7'])
        ->and(fn () => Notifications::channelOf('Admin.7'))->toThrow(InvalidArgumentException::class)
        ->and(Notifications::ownsChannel('private-xk.notifications.7', '7'))->toBeTrue()
        ->and(Notifications::ownsChannel('private-xk.notifications.7', null))->toBeFalse();
    foreach (['private-xk.notifications.8', 'private-xk.notifications.07', 'private-xk.notifications.77', 'private-xk.notifications.7 ',
        'private-xk.notifications.7.x', 'PRIVATE-XK.NOTIFICATIONS.7', 'presence-xk.notifications.7', 'xk.notifications.7'] as $other) {
        expect(Notifications::ownsChannel($other, '7'))->toBeFalse();
    }
    expect(Notifications::keyOf(inboxRequest()))->toBe('7')
        ->and(Notifications::keyOf(inboxRequest(user: 'a.b')))->toBeNull()
        ->and(Notifications::keyOf(inboxRequest(user: null)))->toBeNull();
});

it('refuses another actor\'s notifications channel in the broadcasting middleware', function (): void {
    $call = function (string $channel, ?int $user): int {
        $request = Request::create('/broadcasting/auth', 'POST', ['channel_name' => $channel, 'socket_id' => '1.2']);
        $request->setUserResolver(fn () => $user === null ? null : new GenericUser(['id' => $user]));
        $answer = (new RunChannels)->handle($request, fn () => new JsonResponse(['auth' => 'granted']));
        expect($answer->headers->get('Cache-Control'))->toBe('no-store');

        return $answer->getStatusCode();
    };
    expect($call('private-xk.notifications.7', 7))->toBe(200)
        ->and($call('private-xk.notifications.8', 7))->toBe(403)
        ->and($call('presence-xk.notifications.7', 7))->toBe(403)
        ->and($call('private-xk.notifications.7', null))->toBe(403)
        ->and($call('PRIVATE-XK.NOTIFICATIONS.7', 7))->toBe(403)
        ->and($call('private-orders.7', 7))->toBe(200);
});

it('takes the channel key from the app when it names one', function (): void {
    Notifications::resolveKeyUsing(static fn (Request $request): ?string => 'admin-'.$request->user()?->getAuthIdentifier());
    try {
        expect(Notifications::keyOf(inboxRequest()))->toBe('admin-7')
            ->and(Notifications::ownsChannel('private-xk.notifications.admin-7', Notifications::keyOf(inboxRequest())))->toBeTrue();
        Notifications::resolveKeyUsing(static fn (): string => 'Admin.7');
        expect(Notifications::keyOf(inboxRequest()))->toBeNull();
    } finally {
        Notifications::resolveKeyUsing(null);
    }
});
