import type { LineaTicket, ResumenCorteTicket, VentaTicket } from '../utils/ticket';

export interface Usuario {
  id: number;
  nombre: string;
  username: string;
  rol: 'admin' | 'cajero';
  activo: boolean;
  tema_preferido: 'light' | 'dark';
}

export interface Departamento {
  id: number;
  nombre: string;
  activo: boolean;
}

export interface Producto {
  id: number;
  departamento_id: number;
  departamento?: Departamento;
  codigo_barras: string;
  nombre: string;
  precio_compra: number;
  precio_venta: number;
  controlar_stock: boolean;
  stock_actual: number;
  stock_minimo: number;
  mostrar_boton_rapido: boolean;
  activo: boolean;
}

export interface Cliente {
  id: number;
  nombre: string;
  telefono?: string | null;
  notas?: string | null;
  saldo_deudor: number;
  activo: boolean;
}

export interface TurnoCaja {
  id: number;
  numero_dia?: number | null;
  usuario_id: number;
  usuario?: Usuario;
  fecha_apertura: string;
  fecha_cierre?: string | null;
  estado: 'abierto' | 'cerrado';
  monto_inicial: number;
  total_efectivo_esperado?: number | null;
  total_efectivo_contado?: number | null;
  diferencia_arqueo?: number | null;
}

export interface ItemCarrito {
  uid: string;
  producto_id: number | null;
  codigo_barras: string;
  descripcion_producto: string;
  precio_unitario: number;
  cantidad: number;
  subtotal: number;
  stock_actual?: number;
  controlar_stock?: boolean;
}

export interface PagoItem {
  metodo_pago: 'efectivo' | 'tarjeta' | 'sinpe' | 'credito';
  monto: number;
  monto_recibido?: number;
  vuelto_entregado?: number;
}

/** Existencia actualizada que el servidor devuelve después de una venta o anulación. */
export interface StockActualizado {
  id: number;
  stock_actual: number;
}

export interface ClienteActualizado {
  id: number;
  saldo_deudor: number;
}

export interface RespuestaVenta {
  id: number;
  numero_ticket: number;
  numero_dia?: number | null;
  total: number;
  estado: 'completada' | 'en_espera' | 'anulada';
  motivo_anulacion?: string | null;
  productos_actualizados?: StockActualizado[];
  cliente_actualizado?: ClienteActualizado | null;
}

// ---------------------------------------------------------------------------
// Respuestas de consultas y reportes del API. Laravel entrega los decimales
// como texto o como número según la consulta; por eso los montos son `Monto`.
// ---------------------------------------------------------------------------
export type Monto = number | string;

/** Venta con sus líneas y pagos (ventas del día, tickets en espera, fiados). */
export interface VentaApi extends VentaTicket {
  id: number;
  created_at: string;
  estado: string;
  motivo_anulacion?: string | null;
  cliente_id?: number | null;
  turno_id?: number | null;
  detalles?: (LineaTicket & { id: number; producto_id: number | null })[];
}

export interface MovimientoCajaApi {
  id: number;
  tipo: string;
  metodo_pago: string;
  concepto: string | null;
  monto: Monto;
  created_at: string;
  cliente?: { nombre: string } | null;
}

export interface MovimientoInventarioApi {
  id: number;
  tipo: string;
  cantidad: number;
  stock_anterior: number;
  stock_nuevo: number;
  motivo: string | null;
  created_at: string;
  producto?: { nombre: string } | null;
  usuario?: { nombre: string } | null;
}

export interface CuentaCliente {
  ventas_fiadas: VentaApi[];
  prestamos_y_abonos: MovimientoCajaApi[];
}

export interface TurnoDelDia {
  id: number;
  numero_dia?: number | null;
  cajero: string | null;
  estado: string;
  fecha_apertura: string;
  fecha_cierre: string | null;
  monto_inicial: Monto;
  total_efectivo_esperado: Monto | null;
  total_efectivo_contado: Monto | null;
  diferencia_arqueo: number | null;
  efectivo_dejado_caja?: number | null;
  diferencia_apertura?: number | null;
}

export interface VentaAnulada {
  id: number;
  numero_ticket: number;
  numero_dia?: number | null;
  total: Monto;
  motivo_anulacion: string | null;
  fecha_anulacion?: string | null;
  updated_at: string;
  anulada_por?: { nombre: string } | null;
}

/** Corte de cajero o corte del día (GET turnos/{id}/resumen y turnos/resumen-dia). */
export interface ResumenCorte extends ResumenCorteTicket {
  sin_datos?: boolean;
  cantidad_turnos?: number;
  cajeros?: string[];
  ganancia_bruta_total: Monto;
  movimientos_caja?: MovimientoCajaApi[];
  turnos_del_dia: TurnoDelDia[];
  estadisticas: NonNullable<ResumenCorteTicket['estadisticas']> & {
    primera_venta: string | null;
    ultima_venta: string | null;
  };
  anulaciones: { cantidad: number; monto_total_anulado: Monto; lista: VentaAnulada[] };
  ventas_por_departamento: { departamento: string; unidades_vendidas: Monto; total_ventas: Monto; ganancia_bruta: Monto }[];
  top_productos: { nombre: string; unidades: Monto; total: Monto }[];
}

export interface ProductoDeProveedor {
  id: number;
  codigo_barras: string;
  nombre: string;
  unidades_vendidas: number;
  total_ventas: Monto;
  ganancia: Monto;
}

export interface RankingProveedor {
  id: number;
  departamento: string;
  total_productos_catalogo: number;
  unidades_vendidas: number;
  total_ventas: Monto;
  ganancia: Monto;
  productos: ProductoDeProveedor[];
}

/** Reporte de ventas por período (GET reportes/ventas-periodo). */
export interface ReportePeriodo {
  desde: string;
  hasta: string;
  ventas_totales: number;
  numero_ventas: number;
  venta_promedio: Monto;
  ganancia_total: Monto;
  desglose_pagos: Record<string, number>;
  anulaciones?: { cantidad: number; monto: Monto };
  ventas_por_hora?: { hora: number | string; total_ventas: Monto; cantidad: Monto }[];
  ventas_por_dia?: { fecha: string; total_ventas: Monto; cantidad: Monto }[];
  top_productos: { producto: string; unidades: Monto; total_ventas: Monto; ganancia: Monto }[];
  ranking_proveedores?: RankingProveedor[];
}
