<?php

namespace Wexample\SymfonyShop\Tests\Integration;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Wexample\SymfonyGeo\Entity\AbstractAddress;
use Wexample\SymfonyGeo\Entity\Country;
use Wexample\SymfonyPayment\Enum\PaymentStatus;
use Wexample\SymfonyShop\Entity\ProductAvailability;
use Wexample\SymfonyShop\Entity\Schedule;
use Wexample\SymfonyShop\Enum\CartStatus;
use Wexample\SymfonyShop\Enum\ReservationStatus;
use Wexample\SymfonyShop\Event\CartExpiredEvent;
use Wexample\SymfonyShop\Event\CartPaidEvent;
use Wexample\SymfonyShop\Exception\CartNotEditableException;
use Wexample\SymfonyShop\Exception\OutOfStockException;
use Wexample\SymfonyShop\Repository\CartItemRepository;
use Wexample\SymfonyShop\Repository\StockReservationRepository;
use Wexample\SymfonyShop\Tests\Fixtures\Handler\CartEventRecorder;
use Wexample\SymfonyShop\Tests\Fixtures\Handler\RecordingPaidHandler;

class CheckoutTest extends AbstractCartTestCase
{
    private function events(): CartEventRecorder
    {
        return static::getContainer()->get(CartEventRecorder::class);
    }

    public function testSuccessfulCheckout(): void
    {
        $membership = $this->product(3000, 0, 'membership', 'membership');
        $cart = $this->carts()->create('user-1');
        $this->carts()->addProduct($cart, $membership);

        $belgium = (new Country())->setIsoAlpha2Code('BE')->setIsoAlpha3Code('BEL')->setIsoNumericCode('056')->setName('Belgium');
        $this->em()->persist($belgium);
        $address = (new class () extends AbstractAddress {
        })->setPostalAddress('Rue Neuve 1')->setPostCode('1000')->setCity('Bruxelles')->setCountry($belgium);
        $initiation = $this->checkout()->checkout($cart, 'card', $address);

        $this->assertSame(CartStatus::WaitingPayment, $cart->getStatus());
        $this->assertSame(3000, $this->provider()->requests[0]->amount);
        $this->assertSame('BE', $cart->getBillingAddress()->getCountryCode());
        // Written down: the buyer's address may change, the order's does not.
        $address->setCity('Liège');
        $this->assertSame('Bruxelles', $cart->getBillingAddress()->getCity());
        $this->assertNull($cart->getShippingAddress());

        // Frozen while the payment runs.
        try {
            $this->carts()->addProduct($cart, $membership);
            $this->fail('A cart waiting for payment must refuse new items.');
        } catch (CartNotEditableException) {
        }

        $notification = $this->provider()->succeed($initiation->providerReference);
        $this->payments()->handleNotification($notification);

        $this->assertSame(CartStatus::Paid, $cart->getStatus());
        $this->assertNotNull($cart->getDatePaid());
        $this->assertSame(1, $this->events()->count(CartPaidEvent::class));
        $this->assertCount(1, static::getContainer()->get(RecordingPaidHandler::class)->handled);

        // A replayed success changes nothing.
        $this->payments()->handleNotification($notification);
        $this->assertSame(1, $this->events()->count(CartPaidEvent::class));
        $this->assertCount(1, static::getContainer()->get(RecordingPaidHandler::class)->handled);

        $sales = static::getContainer()->get(CartItemRepository::class)->sumPaidSales($membership);
        $this->assertSame(['quantity' => 1, 'amount' => 3000, 'count' => 1], $sales);
    }

    public function testAPaymentOpenedForAnEarlierContentDoesNotPayTheCart(): void
    {
        $cart = $this->carts()->create();
        $this->carts()->addProduct($cart, $this->product(1000));
        $initiation = $this->checkout()->checkout($cart, 'card');

        // Back to the cart, the payment page left open in another tab: more
        // is added, then the page still open is paid, at its first amount.
        $this->checkout()->reopen($cart);
        $this->carts()->addProduct($cart, $this->product(50000, slug: 'more'));
        $this->payments()->handleNotification($this->provider()->succeed($initiation->providerReference));

        $this->assertSame(CartStatus::Error, $cart->getStatus());
        $this->assertNull($cart->getDatePaid());
        $this->assertSame(0, $this->events()->count(CartPaidEvent::class));
        $this->assertCount(0, static::getContainer()->get(RecordingPaidHandler::class)->handled);
        // The money that came — the first content, its tax included — is
        // known of the cart, for whoever sorts it out.
        $this->assertSame(PaymentStatus::Succeeded, $cart->getPayment()->getStatus());
        $this->assertSame(1200, $cart->getPayment()->getAmount());
        $this->assertGreaterThan(1200, $cart->getPayableAmount());
    }

    public function testFailedPaymentReopensTheCart(): void
    {
        $cart = $this->carts()->create();
        $this->carts()->addProduct($cart, $this->product());
        $initiation = $this->checkout()->checkout($cart, 'card');

        $this->payments()->handleNotification($this->provider()->fail($initiation->providerReference));

        $this->assertSame(CartStatus::Opened, $cart->getStatus());
        $this->assertSame(PaymentStatus::Failed, $cart->getPayment()->getStatus());
    }

    public function testCheckingOutAgainAfterAChangeKeepsTheCartWaitingAndItsStockHeld(): void
    {
        $product = $this->product(1000, 0, slug: 'ticket');
        $availability = (new ProductAvailability())->setQuantity(5);
        $product->addAvailability($availability);
        $this->em()->flush();

        $cart = $this->carts()->create();
        $item = $this->carts()->addProduct($cart, $product);
        $this->checkout()->checkout($cart, 'card');
        $first = $cart->getPayment();

        // Back to the cart, one more unit, then the payment step again.
        $this->checkout()->reopen($cart);
        $this->carts()->setQuantity($item, 2);
        $initiation = $this->checkout()->checkout($cart, 'card');

        // The payment of the old amount was replaced: canceling it is not the
        // buyer giving up, the cart being paid stays frozen and holds its stock.
        $this->assertSame(PaymentStatus::Canceled, $first->getStatus());
        $this->assertSame(2000, $cart->getPayment()->getAmount());
        $this->assertSame(CartStatus::WaitingPayment, $cart->getStatus());
        $this->assertSame(3, $this->stock()->getAvailable($availability));

        $this->payments()->handleNotification($this->provider()->succeed($initiation->providerReference));

        $this->assertSame(CartStatus::Paid, $cart->getStatus());
        $this->assertSame(3, $this->stock()->getAvailable($availability));
    }

    public function testAnotherMethodChosenAfterADeclinedCardKeepsTheStockHeld(): void
    {
        $product = $this->product(1000, 0, slug: 'ticket');
        $availability = (new ProductAvailability())->setQuantity(5);
        $product->addAvailability($availability);
        $this->em()->flush();

        $cart = $this->carts()->create();
        $this->carts()->addProduct($cart, $product, quantity: 2);
        $initiation = $this->checkout()->checkout($cart, 'card');
        $this->payments()->handleNotification($this->provider()->fail($initiation->providerReference));
        $this->assertSame(CartStatus::Opened, $cart->getStatus());

        // Paid by transfer instead: the card payment, failed, is replaced.
        $this->checkout()->checkout($cart, 'transfer');

        $this->assertSame('transfer', $cart->getPayment()->getMethod());
        $this->assertSame(CartStatus::AwaitingValidation, $cart->getStatus());
        $this->assertSame(3, $this->stock()->getAvailable($availability));
    }

    public function testFreeCartIsPaidWithoutProvider(): void
    {
        $cart = $this->carts()->create();
        $this->carts()->addProduct($cart, $this->product(0, 0));

        $this->assertNull($this->checkout()->checkout($cart, 'card'));
        $this->assertSame(CartStatus::Paid, $cart->getStatus());
        $this->assertSame([], $this->provider()->requests);
    }

    public function testReservation(): void
    {
        $product = $this->product(1000, 0, slug: 'seat');
        $schedule = (new Schedule())->setDateStart(new \DateTimeImmutable('+1 month'));
        $availability = (new ProductAvailability())->setSchedule($schedule)->setQuantity(1);
        $product->addAvailability($availability);
        $this->em()->persist($schedule);
        $this->em()->flush();

        $first = $this->carts()->create();
        $this->carts()->addProduct($first, $product, schedule: $schedule);
        $second = $this->carts()->create();
        $this->carts()->addProduct($second, $product, schedule: $schedule);

        $initiation = $this->checkout()->checkout($first, 'card');
        $this->assertSame(0, $this->stock()->getAvailable($availability));

        try {
            $this->checkout()->checkout($second, 'card');
            $this->fail('The last seat is held by the first cart.');
        } catch (OutOfStockException $exception) {
            $this->assertSame(0, $exception->available);
        }

        $this->payments()->handleNotification($this->provider()->succeed($initiation->providerReference));
        $this->assertSame(0, $this->stock()->getAvailable($availability));

        // Sold out keeps the row.
        $this->em()->clear();
        $this->assertNotNull($this->em()->find(ProductAvailability::class, $availability->getId()));
    }

    public function testACartCheckedOutAgainIsNotRefusedTheLastUnitItHolds(): void
    {
        $product = $this->product(1000, 0, slug: 'seat');
        $availability = (new ProductAvailability())->setQuantity(1);
        $product->addAvailability($availability);
        $this->em()->flush();

        $cart = $this->carts()->create();
        $this->carts()->addProduct($cart, $product);
        $this->checkout()->checkout($cart, 'card');
        $this->assertSame(0, $this->stock()->getAvailable($availability));

        // The payment step submitted a second time: the last seat is the cart's own.
        $this->checkout()->checkout($cart, 'card');

        $this->assertSame(CartStatus::WaitingPayment, $cart->getStatus());
        $this->assertSame(0, $this->stock()->getAvailable($availability));
        $this->assertCount(1, static::getContainer()->get(StockReservationRepository::class)->findActiveForCart($cart));
    }

    public function testACartRefusedOnItsWayBackThroughCheckoutHoldsWhatItHeld(): void
    {
        $product = $this->product(1000, 0, slug: 'seat');
        $availability = (new ProductAvailability())->setQuantity(2);
        $product->addAvailability($availability);
        $this->em()->flush();

        $cart = $this->carts()->create();
        $this->carts()->addProduct($cart, $product, quantity: 2);
        $this->checkout()->checkout($cart, 'card');

        // A seat is taken out of sale while the cart is being paid.
        $availability->setQuantity(1);
        $this->em()->flush();

        try {
            $this->checkout()->checkout($cart, 'card');
            $this->fail('Two seats cannot be held any more.');
        } catch (OutOfStockException $exception) {
            // Its own two seats are not counted against it: one is left.
            $this->assertSame(1, $exception->available);
        }

        // Nothing changed: the cart still waits for its payment, its seats held.
        $held = static::getContainer()->get(StockReservationRepository::class)->findActiveForCart($cart);
        $this->assertSame(CartStatus::WaitingPayment, $cart->getStatus());
        $this->assertSame([ReservationStatus::Active], array_map(static fn ($reservation) => $reservation->getStatus(), $held));
        $this->assertSame(0, $this->stock()->getAvailable($availability));

        // Reopened, it lets go of them.
        $this->checkout()->reopen($cart);
        $this->assertSame(1, $this->stock()->getAvailable($availability));
    }

    public function testExpiryReleasesStock(): void
    {
        $product = $this->product(1000, 0, slug: 'ticket');
        $availability = (new ProductAvailability())->setQuantity(3);
        $product->addAvailability($availability);
        $this->em()->flush();

        $cart = $this->carts()->create();
        $this->carts()->addProduct($cart, $product, quantity: 2);
        $this->checkout()->checkout($cart, 'card');
        $this->assertSame(1, $this->stock()->getAvailable($availability));

        $cart->setDateUpdated(new \DateTimeImmutable('-3 hours'));
        $this->em()->flush();

        $tester = new CommandTester((new Application(static::$kernel))->find('shop:expire'));
        $this->assertSame(0, $tester->execute(['--older-than' => 'PT2H']));
        $this->assertStringContainsString('1 cart(s) expired', $tester->getDisplay());

        $this->assertSame(CartStatus::Expired, $cart->getStatus());
        $this->assertSame(3, $this->stock()->getAvailable($availability));
        $this->assertSame(1, $this->events()->count(CartExpiredEvent::class));
    }
}
