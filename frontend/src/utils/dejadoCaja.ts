/** Lo que se envía al cerrar: null = todavía sigue a lo contado (se deja todo). */
export const efectivoDejadoValor = (contado: string, dejado: string | null): number =>
  Number(dejado ?? contado) || 0;

/** true si se intenta dejar en caja más de lo contado (el servidor también lo rechaza). */
export const dejadoInvalido = (contado: string, dejado: string | null): boolean =>
  contado !== '' && efectivoDejadoValor(contado, dejado) > Number(contado);
