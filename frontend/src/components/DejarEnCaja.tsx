import React from 'react';
import { dejadoInvalido, efectivoDejadoValor } from '../utils/dejadoCaja';

interface Props {
  contado: string;
  dejado: string | null;
  onChange: (valor: string | null) => void;
  disabled?: boolean;
}

/**
 * Al cerrar un turno: cuánto queda en la gaveta para el turno siguiente. Lo demás se lleva a la
 * caja fuerte; es un dato del turno y no cambia su esperado ni su diferencia.
 */
export const DejarEnCaja: React.FC<Props> = ({ contado, dejado, onChange, disabled }) => {
  if (contado === '') return null;
  const valorDejado = efectivoDejadoValor(contado, dejado);
  const aCajaFuerte = Math.round((Number(contado) - valorDejado) * 100) / 100;
  const invalido = dejadoInvalido(contado, dejado);

  return (
    <div className="mb-3">
      <label className="form-label fw-bold">Dejar en caja para el siguiente turno (₡)</label>
      <input
        type="number"
        step="any"
        min="0"
        className={`form-control fw-bold ${invalido ? 'is-invalid' : ''}`}
        value={dejado ?? contado}
        disabled={disabled}
        onKeyDown={(e) => {
          if (e.key === '-' || e.key === 'e' || e.key === 'E') e.preventDefault();
        }}
        onChange={(e) => onChange(e.target.value)}
      />
      {invalido ? (
        <div className="invalid-feedback d-block">No se puede dejar en caja más de lo contado.</div>
      ) : (
        <div className="form-text">
          {aCajaFuerte > 0
            ? `A la caja fuerte: ₡${aCajaFuerte.toLocaleString('es-CR', { minimumFractionDigits: 2 })}`
            : 'Se deja todo lo contado en la caja.'}
        </div>
      )}
    </div>
  );
};
