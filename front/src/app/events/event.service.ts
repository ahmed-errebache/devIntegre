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
  /** Calculé par l'API : capacity - nombre d'inscriptions (ticket 1). */
  remainingPlaces: number;
  /** Prix en centimes (500 = 5,00 €), 0 = gratuit (ticket 2). */
  price: number;
  free: boolean;
}

/** Collection au format JSON-LD / Hydra renvoyée par API Platform. */
export interface HydraCollection<T> {
  member: T[];
  totalItems: number;
}

@Injectable({ providedIn: 'root' })
export class EventService {
  private readonly http = inject(HttpClient);

  list(): Observable<EventItem[]> {
    return this.http
      .get<HydraCollection<EventItem>>('/api/events')
      .pipe(map((collection) => collection.member));
  }
}
