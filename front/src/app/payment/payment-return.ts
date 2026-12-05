import { HttpErrorResponse } from '@angular/common/http';
import { Component, DestroyRef, inject, input, OnInit, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { switchMap, take, takeWhile, timer } from 'rxjs';
import { apiErrorMessage } from '../core/api-error';
import { EventService } from '../events/event.service';

type State = 'checking' | 'paid' | 'slow' | 'gone' | 'cancelled' | 'released' | 'error';

/**
 * Page de retour après Stripe Checkout : /payment/return?status=success&registration=12
 *
 * Le retour navigateur ne PROUVE rien (n'importe qui peut ouvrir cette URL) :
 * on attend que l'API ait reçu le webhook signé de Stripe, en interrogeant l'inscription toutes les 2 s.
 */
@Component({
  selector: 'app-payment-return',
  imports: [RouterLink],
  template: `
    <h1>Paiement</h1>

    @switch (state()) {
      @case ('checking') {
        <p role="status">Paiement reçu par Stripe, confirmation en cours… ⏳</p>
        <p class="muted">Ne fermez pas cette page, cela prend quelques secondes.</p>
      }
      @case ('paid') {
        <p role="status">
          <span class="badge badge-ok">Payé</span> Votre place est confirmée. Merci !
        </p>
      }
      @case ('slow') {
        <p role="status">
          La confirmation prend plus de temps que prévu. Elle apparaîtra automatiquement dans vos
          inscriptions dès que Stripe nous l’aura transmise.
        </p>
      }
      @case ('gone') {
        <p class="error" role="alert">
          Cette réservation n’existe plus (délai de paiement dépassé ou annulation).
        </p>
      }
      @case ('cancelled') {
        <p role="status">
          Paiement annulé. Votre place reste réservée jusqu’à 30 minutes, puis elle sera libérée.
        </p>
        <div class="actions">
          <button type="button" class="secondary" [disabled]="busy()" (click)="release()">
            Libérer ma place maintenant
          </button>
        </div>
      }
      @case ('released') {
        <p role="status">Votre place a été libérée.</p>
      }
      @case ('error') {
        <p class="error" role="alert">{{ error() }}</p>
      }
    }

    <p><a routerLink="/events">← Retour aux événements</a></p>
  `,
})
export class PaymentReturn implements OnInit {
  private readonly eventService = inject(EventService);
  private readonly destroyRef = inject(DestroyRef);

  /** Paramètres de l'URL, injectés par le routeur (withComponentInputBinding). */
  readonly status = input<string>();
  readonly registration = input<string>();

  protected readonly state = signal<State>('checking');
  protected readonly error = signal<string | null>(null);
  protected readonly busy = signal(false);

  ngOnInit(): void {
    const registrationId = Number(this.registration());
    if (!registrationId) {
      this.fail('Lien de retour incomplet.');
    } else if (this.status() === 'success') {
      this.waitForConfirmation(registrationId);
    } else {
      this.state.set('cancelled');
    }
  }

  protected release(): void {
    this.busy.set(true);
    this.eventService.cancel(Number(this.registration())).subscribe({
      next: () => this.state.set('released'),
      error: (err: unknown) => this.fail(apiErrorMessage(err)),
    });
  }

  /** Interroge l'inscription toutes les 2 s (30 s maximum) jusqu'à ce qu'elle passe en « payée ». */
  private waitForConfirmation(registrationId: number): void {
    timer(0, 2000)
      .pipe(
        take(15),
        switchMap(() => this.eventService.registration(registrationId)),
        takeWhile((registration) => registration.status !== 'paid', true),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe({
        next: (registration) => {
          if (registration.status === 'paid') {
            this.state.set('paid');
          }
        },
        complete: () => {
          if (this.state() === 'checking') {
            this.state.set('slow');
          }
        },
        error: (err: unknown) => {
          if (err instanceof HttpErrorResponse && err.status === 404) {
            this.state.set('gone');
          } else {
            this.fail(apiErrorMessage(err));
          }
        },
      });
  }

  private fail(message: string): void {
    this.error.set(message);
    this.state.set('error');
  }
}
