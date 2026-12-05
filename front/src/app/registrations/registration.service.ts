import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { map, Observable } from 'rxjs';
import { HydraCollection } from '../events/event.service';

/** Forme d'une Registration renvoyée par l'API (voir api/src/Entity/Registration.php). */
export interface RegistrationItem {
  id: number;
  /** IRI de l'événement, ex. "/api/events/3". */
  event: string;
  createdAt: string;
  status: 'confirmed' | 'pending_payment' | 'paid';
  /** Page de paiement Stripe, pour un événement payant (ticket 2). */
  checkoutUrl: string | null;
  /** Le billet PDF a été généré par le worker (ticket 3). */
  ticketReady: boolean;
}

@Injectable({ providedIn: 'root' })
export class RegistrationService {
  private readonly http = inject(HttpClient);

  /** Mes inscriptions (l'API filtre sur l'utilisateur connecté). */
  mine(): Observable<RegistrationItem[]> {
    return this.http
      .get<HydraCollection<RegistrationItem>>('/api/registrations')
      .pipe(map((collection) => collection.member));
  }

  register(eventId: number): Observable<RegistrationItem> {
    return this.http.post<RegistrationItem>(
      '/api/registrations',
      { event: `/api/events/${eventId}` },
      { headers: { 'Content-Type': 'application/ld+json' } },
    );
  }

  /** Le PDF du billet. En blob via HttpClient pour que l'intercepteur ajoute le JWT. */
  downloadTicket(registrationId: number): Observable<Blob> {
    return this.http.get(`/api/registrations/${registrationId}/ticket`, { responseType: 'blob' });
  }

  cancel(registrationId: number): Observable<void> {
    return this.http.delete<void>(`/api/registrations/${registrationId}`);
  }
}

/** Transforme une erreur HTTP d'API Platform en message lisible pour l'utilisateur. */
export function apiErrorMessage(err: unknown): string {
  if (!(err instanceof HttpErrorResponse)) {
    return 'Erreur inattendue.';
  }
  if (err.status === 0) {
    return "L'API ne répond pas. Réessayez dans un instant.";
  }
  const body = err.error as { detail?: string; 'hydra:description'?: string } | null;

  return body?.detail ?? body?.['hydra:description'] ?? `Erreur ${err.status}.`;
}
