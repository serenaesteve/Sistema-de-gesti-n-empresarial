#!/usr/bin/env python3
"""
Genera las hojas de cálculo de partida de Lluerna Ceràmica S.L. (empresa ficticia), tal y como las tendría en Excel
antes de usar el ERP: clientes, proveedores y catálogo de productos con su stock inicial.

    python3 empresa/lluerna/generar.py        # escribe empresa/lluerna/datos/*.csv

Formato de Excel en español: separador «;», decimales con coma y UTF-8 con BOM. Siempre salen los mismos datos
(semilla fija). Los NIF, CIF e IBAN tienen bien sus dígitos de control porque el ERP los comprueba; los correos
son del dominio reservado .example y no pertenecen a nadie.
"""
import csv
import random
from pathlib import Path

DATOS = Path(__file__).resolve().parent / 'datos'
azar = random.Random(2019)   # el año en que abrió el taller


def cif(letra='B'):
    digitos = [azar.randint(0, 9) for _ in range(7)]
    suma = sum(digitos[i] for i in (1, 3, 5)) + sum(sum(divmod(digitos[i] * 2, 10)) for i in (0, 2, 4, 6))
    return letra + ''.join(map(str, digitos)) + str((10 - suma % 10) % 10)


def dni():
    n = azar.randint(10_000_000, 79_999_999)
    return f'{n}{"TRWAGMYFPDXBNJZSQVHLCKE"[n % 23]}'


def iban():
    bban = '9000' + f'{azar.randint(0, 9999):04d}' + f'{azar.randint(10, 99)}' + f'{azar.randint(0, 9_999_999_999):010d}'
    control = 98 - int(bban + '142800') % 97
    return f'ES{control:02d}{bban}'


def telefono(fijo=True):
    return (f'96{azar.randint(1000000, 9999999)}' if fijo else f'6{azar.randint(10000000, 99999999)}')


SIN_TILDES = str.maketrans('áéíóúàèòïüçñ', 'aeiouaeoiucn')


def importe(valor):
    return f'{valor:.2f}'.replace('.', ',')


def escribir(nombre, cabecera, filas):
    DATOS.mkdir(exist_ok=True)
    with open(DATOS / nombre, 'w', encoding='utf-8-sig', newline='') as f:
        w = csv.writer(f, delimiter=';')
        w.writerow(cabecera)
        w.writerows(filas)
    print(f'  {nombre}: {len(filas)} filas')


# ---------- Clientes ----------
# (empresa, contacto, canal, condiciones, ciudad, cp, dirección)
EMPRESAS = [
    ('Arrossos Sequiol S.L.', 'Vicent Climent', 'restaurante', '30 días', 'València', '46011', 'C/ del Mar de Cabanyal 18'),
    ('Taverna El Rogle', 'Marta Senent', 'restaurante', '30 días', 'València', '46002', 'Pl. del Rogle 3'),
    ('Casa Marjal Restaurant S.L.', 'Toni Ribes', 'restaurante', '30 días', 'Sueca', '46410', 'Av. de la Marjal 41'),
    ('Bistró Rajolí', 'Lucía Gimeno', 'restaurante', 'contado', 'València', '46005', 'C/ de Russafa 66'),
    ('La Cuina de Tona S.L.', 'Antonia Peris', 'restaurante', '30 días', 'Xàtiva', '46800', 'C/ Montcada 12'),
    ('Fumeral Gastronomia S.L.', 'Pau Bellver', 'restaurante', '60 días', 'Alacant', '03002', 'Rambla Méndez Núñez 70'),
    ('Mesón del Palmar', 'José Luis Sanchis', 'restaurante', 'contado', 'Elx', '03203', 'C/ del Palmar 9'),
    ('Arrocería Barraca Blanca S.L.', 'Rosa Mompó', 'restaurante', '30 días', 'El Palmar', '46012', 'C/ Caleta 22'),
    ('Atelier Nòrdic Food S.L.', 'Ingrid Soler', 'restaurante', '30 días', 'Barcelona', '08003', 'C/ de la Princesa 31'),
    ('Taberna Azulejo', 'Diego Martos', 'restaurante', 'contado', 'Madrid', '28012', 'C/ del Ave María 14'),
    ('Ostrería Nàcar S.L.', 'Clara Ivars', 'restaurante', '30 días', 'Dénia', '03700', 'Explanada del Port 7'),
    ('Raïm Wine Bar', 'Hèctor Mas', 'restaurante', 'contado', 'Castelló de la Plana', '12001', 'C/ Major 88'),
    ('Hotel Palmeral de Llevant S.A.', 'Silvia Albors', 'hotel', '60 días', 'Alacant', '03016', 'Av. de la Costa Blanca 140'),
    ('Hostal Vora Mar S.L.', 'Jordi Llopis', 'hotel', '30 días', 'Dénia', '03700', 'Ctra. de les Marines 25'),
    ('Masia Cal Teixidor S.L.', 'Montse Ferrer', 'hotel', '30 días', 'Morella', '12300', 'Partida Teixidor s/n'),
    ('Hotel Rambla Antiga S.L.', 'Carmen Ruiz', 'hotel', '60 días', 'Barcelona', '08002', 'C/ Ample 19'),
    ('Agroturismo Les Moreres', 'Bernat Vidal', 'hotel', '30 días', 'Ontinyent', '46870', 'Camí de les Moreres 4'),
    ('Terra i Taula Botiga S.L.', 'Núria Pons', 'tienda', '30 días', 'València', '46003', 'C/ de Cavallers 25'),
    ('Objetos con Alma S.L.', 'Beatriz Lozano', 'tienda', '30 días', 'Madrid', '28004', 'C/ de Fuencarral 102'),
    ('La Cerámica de Gràcia S.L.', 'Oriol Puig', 'tienda', '30 días', 'Barcelona', '08012', 'C/ de Verdi 47'),
    ('Casa Tarongina Decoración', 'Elena Vives', 'tienda', 'contado', 'València', '46004', 'C/ de Colón 60'),
    ('Mercat de Disseny S.L.', 'Aitana Roig', 'tienda', '30 días', 'Alacant', '03001', 'C/ de San Francisco 15'),
    ('Nido Concept Store', 'Paula Herrero', 'tienda', '30 días', 'Bilbao', '48005', 'C/ de la Ribera 6'),
    ('Arcilla y Lino S.L.', 'Sofía Navarro', 'tienda', '60 días', 'Sevilla', '41004', 'C/ de Santa María la Blanca 11'),
    ('Distribuciones Hostelería Túria S.L.', 'Ramón Esteve', 'distribuidor', '60 días', 'Paterna', '46980', 'Pol. Fuente del Jarro, C/ Ciudad de Sevilla 30'),
    ('Equipaments Cuina Llevant S.L.', 'Ferran Doménech', 'distribuidor', '60 días', 'Gandia', '46701', 'Av. del Grau 112'),
]
PARTICULARES = [
    ('Laura Ortega Beltrán', 'Madrid', '28010'), ('Marc Sabater Llorens', 'Barcelona', '08015'), ('Irene Calabuig Puchol', 'València', '46021'),
    ('Javier Soriano Gil', 'Zaragoza', '50004'), ('Ana Belén Torres', 'Murcia', '30001'), ('Pablo Ferrandis Mira', 'Alcoi', '03801'),
    ('Elisa Monfort Ramos', 'Castelló de la Plana', '12003'), ('Nerea Agirre Lasa', 'Donostia', '20004'), ('Carlos Benet Sanz', 'Torrent', '46900'),
    ('Mireia Climent Boix', 'València', '46010'), ('Rubén Cano Muñoz', 'Granada', '18002'), ('Teresa Albiol Font', 'Tarragona', '43001'),
    ('Hugo Martí Esteve', 'Manises', '46940'), ('Lorena Vidal Gómez', 'Madrid', '28015'),
]
CALLES = ['C/ Major', 'Av. del Port', 'C/ de la Pau', 'C/ Sant Vicent', 'Pl. de la Vila', 'C/ Nova', 'Av. de Blasco Ibáñez', 'C/ del Sol']


def clientes():
    filas = []
    for empresa, contacto, canal, condiciones, ciudad, cp, direccion in EMPRESAS:
        dominio = ''.join(c for c in empresa.lower().translate(SIN_TILDES).split(' s.')[0] if c.isalnum())[:18]
        # El nombre del cliente es el comercial (el del rótulo); la razón social, la de las facturas
        comercial = empresa.replace(' S.L.', '').replace(' S.A.', '').replace(' Restaurant', '').replace(' Botiga', '').replace(' Gastronomia', '')
        filas.append([comercial, empresa, cif(), f'{contacto.split()[0].lower().translate(SIN_TILDES)}@{dominio}.example', telefono(True), direccion, ciudad, cp,
                      iban() if condiciones != 'contado' else '', 'activo', canal, condiciones,
                      'Pide la vajilla con su logotipo' if canal in ('restaurante', 'hotel') and azar.random() < .4 else '', contacto])
    for nombre, ciudad, cp in PARTICULARES:
        usuario = nombre.split()[0].lower() + '.' + nombre.split()[1].lower()
        usuario = usuario.translate(SIN_TILDES)
        filas.append([nombre, '', dni(), f'{usuario}@correo.example', telefono(False), f'{azar.choice(CALLES)} {azar.randint(1, 120)}', ciudad, cp,
                      '', 'activo', 'particular', 'contado', 'Compra por la tienda online', ''])
    # Dos contactos que todavía no han comprado (vinieron a la feria de Manises)
    filas.append(['Cafetería Lluna Nova', 'Lluna Nova Cafè S.L.', cif(), 'andrea@llunanova.example', telefono(True), 'C/ de Sueca 40', 'València', '46006', '', 'potencial', 'restaurante', '30 días', 'Conocida en la Fira de Ceràmica de Manises', 'Andrea Bosch'])
    filas.append(['Hotel Faro Blanco', 'Faro Blanco Hoteles S.L.', cif(), 'gonzalo@farohotel.example', telefono(True), 'Paseo Marítimo 2', 'Benicàssim', '12560', '', 'potencial', 'hotel', '60 días', 'Pidió muestras de la colección Salnitre', 'Gonzalo Prieto'])
    escribir('clientes.csv', ['Nombre', 'Empresa', 'NIF / CIF', 'Email', 'Teléfono', 'Dirección', 'Ciudad', 'Código postal', 'IBAN', 'Estado',
                              'Canal', 'Condiciones de pago', 'Notas', 'Persona de contacto'], filas)


# ---------- Proveedores (lo que Lluerna compra para revender en la tienda del taller) ----------

def proveedores():
    filas = [
        ['Teixits de la Vall S.L.', cif(), 'pedidos@teixitsvall.example', telefono(True), 'Ontinyent', '46870', iban()],
        ['Olivera Artesans S.Coop.', cif('F'), 'hola@oliveraartesans.example', telefono(True), 'Tortosa', '43500', iban()],
        ['Cartonatges Túria S.L.', cif(), 'comercial@cartonatgesturia.example', telefono(True), 'Riba-roja de Túria', '46190', iban()],
        ['Ferreteria Industrial Manises S.L.', cif(), 'ventas@fimanises.example', telefono(True), 'Manises', '46940', iban()],
    ]
    escribir('proveedores.csv', ['Nombre', 'NIF / CIF', 'Email', 'Teléfono', 'Ciudad', 'Código postal', 'IBAN'], filas)


# ---------- Productos ----------
# pieza: (categoría, precio, coste, plazo de fabricación en días, peso en g)
PIEZAS = {
    'Plato llano 27 cm': ('Plato', 18.50, 6.10, 12, 690), 'Plato hondo 22 cm': ('Plato', 16.90, 5.60, 12, 560),
    'Plato de postre 20 cm': ('Plato', 13.50, 4.40, 12, 430), 'Plato de pizza 32 cm': ('Plato', 23.00, 7.80, 14, 980),
    'Cuenco 14 cm': ('Cuenco', 11.90, 3.70, 10, 320), 'Cuenco de ramen 18 cm': ('Cuenco', 19.50, 6.30, 12, 610),
    'Taza de café 90 ml': ('Taza', 9.80, 3.10, 10, 160), 'Taza de desayuno 300 ml': ('Taza', 14.20, 4.60, 10, 340),
    'Jarra 1 l': ('Jarra', 32.00, 10.90, 16, 1150), 'Fuente ovalada 34 cm': ('Fuente', 39.00, 13.20, 16, 1500),
    'Bandeja rectangular 30 cm': ('Fuente', 28.00, 9.40, 14, 1100), 'Aceitera 250 ml': ('Mesa', 24.00, 8.10, 14, 380),
}
COLECCIONES = {
    'albufera': ('Esmalte azul albufera', list(PIEZAS)),
    'horta': ('Esmalte verde horta', ['Plato llano 27 cm', 'Plato hondo 22 cm', 'Plato de postre 20 cm', 'Cuenco 14 cm', 'Taza de café 90 ml', 'Taza de desayuno 300 ml', 'Jarra 1 l', 'Bandeja rectangular 30 cm']),
    'salnitre': ('Esmalte mate arena', ['Plato llano 27 cm', 'Plato hondo 22 cm', 'Plato de postre 20 cm', 'Plato de pizza 32 cm', 'Cuenco 14 cm', 'Cuenco de ramen 18 cm', 'Taza de café 90 ml', 'Fuente ovalada 34 cm']),
    'mediterrània': ('Reflejo metálico (tercer fuego)', ['Plato llano 27 cm', 'Plato de postre 20 cm', 'Cuenco 14 cm', 'Fuente ovalada 34 cm']),
}
COMPLEMENTOS = [
    ('Mantel de lino 150 × 250 cm', 'Textil', 49.00, 21.00, 0, 520), ('Servilletas de lino (4 uds.)', 'Textil', 22.00, 9.50, 0, 180),
    ('Tabla de olivo para servir', 'Madera', 34.00, 15.00, 0, 900), ('Caja de regalo', 'Embalaje', 2.50, 0.80, 0, 150),
]


def productos():
    filas = []
    for coleccion, (esmalte, piezas) in COLECCIONES.items():
        recargo = 1.35 if coleccion == 'mediterrània' else 1
        for pieza in piezas:
            categoria, precio, coste, plazo, peso = PIEZAS[pieza]
            stock = azar.randint(25, 90) if coleccion != 'mediterrània' else azar.randint(8, 24)
            filas.append([f'{pieza} · {coleccion.capitalize()}', categoria, importe(round(precio * recargo, 1)), stock, coleccion, esmalte,
                          importe(round(coste * (1.6 if coleccion == 'mediterrània' else 1), 2)), plazo + (8 if coleccion == 'mediterrània' else 0), peso,
                          'no' if coleccion == 'mediterrània' else 'sí'])
    for nombre, categoria, precio, coste, plazo, peso in COMPLEMENTOS:
        filas.append([nombre, categoria, importe(precio), azar.randint(12, 40), 'complementos', '', importe(coste), plazo, peso, 'no'])
    escribir('productos.csv', ['Nombre', 'Categoría', 'Precio', 'Stock', 'Colección', 'Esmalte', 'Coste de fabricación', 'Plazo de fabricación (días)',
                               'Peso (g)', 'Apto para lavavajillas'], filas)


if __name__ == '__main__':
    print('Hojas de Lluerna Ceràmica (empresa ficticia):')
    clientes()
    proveedores()
    productos()
