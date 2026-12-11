import { CurrencyPipe, DatePipe } from '@angular/common';
import { Component, computed, inject, signal } from '@angular/core';
import { forkJoin } from 'rxjs';
import { apiErrorMessage } from '../core/api-error';
import { EventItem, eventIri, EventService, Registration } from './event.service';

@Component({
  selector: 'app-event-list',
  imports: [CurrencyPipe, DatePipe],
  template: `
    <h1>Événements à venir</h1>

    @if (error()) {
      <p class="error" role="alert">{{ error() }}</p>
    } @else if (events() === null) {
      <p>Chargement…</p>
    } @else {
      <ul class="cards">
        @for (event of events(); track event.id) {
          <li class="card">
            <h2>{{ event.title }}</h2>
            <p>{{ event.startsAt | date: 'EEEE d MMMM y, HH:mm' }} · {{ event.location }}</p>
            <p class="muted">
              {{ event.price === 0 ? 'Gratuit' : (event.price / 100 | currency: 'EUR') }} ·
              {{ event.remainingPlaces }} place(s) restante(s) sur {{ event.capacity }}
            </p>

            <div class="actions">
              @if (registrationFor(event); as registration) {
                @switch (registration.status) {
                  @case ('paid') {
                    <span class="badge badge-ok">Payé</span>
                  }
                  @case ('pending_payment') {
                    <span class="badge badge-pending">Paiement en attente</span>
                    @if (registration.checkoutUrl) {
                      <!-- Lien normal vers la page Stripe : la session reste valable 30 minutes -->
                      <a class="button" [href]="registration.checkoutUrl">
                        Payer {{ event.price / 100 | currency: 'EUR' }}
                      </a>
                    }
                  }
                  @default {
                    <span class="badge badge-ok">Inscrit</span>
                  }
                }
                @if (registration.status !== 'paid') {
                  <button
                    type="button"
                    class="secondary"
                    [disabled]="busyEventId() === event.id"
                    (click)="cancel(event, registration)"
                  >
                    Annuler
                  </button>
                }
              } @else if (event.remainingPlaces === 0) {
                <span class="badge badge-full">Complet</span>
              } @else {
                <button
                  type="button"
                  [disabled]="busyEventId() === event.id"
                  (click)="register(event)"
                >
                  @if (busyEventId() === event.id) {
                    {{ event.price > 0 ? 'Redirection vers le paiement…' : 'Inscription…' }}
                  } @else if (event.price > 0) {
                    S’inscrire · {{ event.price / 100 | currency: 'EUR' }}
                  } @else {
                    S’inscrire
                  }
                </button>
              }
            </div>

            @if (actionError()?.eventId === event.id) {
              <p class="error" role="alert">{{ actionError()?.message }}</p>
            }
          </li>
        } @empty {
          <li>Aucun événement pour le moment.</li>
        }
      </ul>
    }
  `,
})
export class EventList {
  private readonly eventService = inject(EventService);

  protected readonly events = signal<EventItem[] | null>(null);
  protected readonly error = signal<string | null>(null);
  /** Mes inscriptions, rangées par IRI d'événement ("/api/events/3" -> inscription). */
  private readonly registrations = signal<Registration[]>([]);
  private readonly registrationsByEvent = computed(
    () => new Map(this.registrations().map((registration) => [registration.event, registration])),
  );
  /** Événement dont une action (inscription / annulation) est en cours : son bouton est désactivé. */
  protected readonly busyEventId = signal<number | null>(null);
  /** Erreur de la dernière action, affichée sous la carte de l'événement concerné. */
  protected readonly actionError = signal<{ eventId: number; message: string } | null>(null);

  constructor() {
    this.load();
  }

  protected registrationFor(event: EventItem): Registration | undefined {
    return this.registrationsByEvent().get(eventIri(event.id));
  }

  protected register(event: EventItem): void {
    this.startAction(event);
    this.eventService.register(event.id).subscribe({
      next: (registration) => {
        if (registration.checkoutUrl) {
          // Événement payant : direction la page de paiement Stripe (le bouton reste désactivé)
          window.location.assign(registration.checkoutUrl);
          return;
        }
        this.registrations.update((list) => [...list, registration]);
        this.updateRemainingPlaces(event.id, -1);
        this.busyEventId.set(null);
      },
      error: (err: unknown) => this.failAction(event, err),
    });
  }

  protected cancel(event: EventItem, registration: Registration): void {
    this.startAction(event);
    this.eventService.cancel(registration.id).subscribe({
      next: () => {
        this.registrations.update((list) => list.filter((r) => r.id !== registration.id));
        this.updateRemainingPlaces(event.id, +1);
        this.busyEventId.set(null);
      },
      error: (err: unknown) => this.failAction(event, err),
    });
  }

  /** Charge les événements ET mes inscriptions en parallèle. */
  private load(): void {
    forkJoin({
      events: this.eventService.list(),
      registrations: this.eventService.myRegistrations(),
    }).subscribe({
      next: ({ events, registrations }) => {
        this.events.set(events);
        this.registrations.set(registrations);
      },
      error: () =>
        this.error.set("Impossible de charger les événements. L'API est-elle démarrée ?"),
    });
  }

  private startAction(event: EventItem): void {
    this.busyEventId.set(event.id);
    this.actionError.set(null);
  }

  /** L'action a échoué (complet entre-temps, déjà inscrit...) : on affiche le message et on resynchronise. */
  private failAction(event: EventItem, err: unknown): void {
    this.busyEventId.set(null);
    this.actionError.set({ eventId: event.id, message: apiErrorMessage(err) });
    this.load();
  }

  private updateRemainingPlaces(eventId: number, delta: number): void {
    this.events.update((events) =>
      (events ?? []).map((e) =>
        e.id === eventId ? { ...e, remainingPlaces: e.remainingPlaces + delta } : e,
      ),
    );
  }
}
