import { HttpClient } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { map, Observable } from 'rxjs';

/** Forme d'un Event renvoyé par l'API (voir api/src/Entity/Event.php). */
export interface EventItem {
  id: number;
  title: string;
  description: string | null;
  startsAt: string;
  location: string;
  capacity: number;
  /** Prix en centimes (800 = 8,00 €), 0 = gratuit. */
  price: number;
  remainingPlaces: number;
}

/** Inscription de l'utilisateur connecté (voir api/src/Entity/Registration.php). */
export interface Registration {
  id: number;
  /** IRI de l'événement, ex. "/api/events/3" */
  event: string;
  status: 'confirmed' | 'pending_payment' | 'paid';
  createdAt: string;
  /** Ticket 2 : URL de la page de paiement Stripe, tant que l'inscription attend son paiement. */
  checkoutUrl?: string;
}

/** Collection au format JSON-LD / Hydra renvoyée par API Platform. */
interface HydraCollection<T> {
  member: T[];
  totalItems: number;
}

/** IRI d'un événement, telle que l'API l'attend et la renvoie. */
export function eventIri(eventId: number): string {
  return `/api/events/${eventId}`;
}

@Injectable({ providedIn: 'root' })
export class EventService {
  private readonly http = inject(HttpClient);

  list(): Observable<EventItem[]> {
    return this.http
      .get<HydraCollection<EventItem>>('/api/events')
      .pipe(map((collection) => collection.member));
  }

  /** Les inscriptions de l'utilisateur connecté uniquement (filtrées par l'API). */
  myRegistrations(): Observable<Registration[]> {
    return this.http
      .get<HydraCollection<Registration>>('/api/registrations')
      .pipe(map((collection) => collection.member));
  }

  /** Une inscription (403 si elle appartient à quelqu'un d'autre, 404 si elle n'existe plus). */
  registration(registrationId: number): Observable<Registration> {
    return this.http.get<Registration>(`/api/registrations/${registrationId}`);
  }

  register(eventId: number): Observable<Registration> {
    return this.http.post<Registration>('/api/registrations', { event: eventIri(eventId) });
  }

  cancel(registrationId: number): Observable<void> {
    return this.http.delete<void>(`/api/registrations/${registrationId}`);
  }
}
