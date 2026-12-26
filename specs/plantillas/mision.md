# Encargo de misión — <título corto>

> Plantilla para encargar una misión. Llena lo que sepas; lo que dejes en blanco lo determina Claude
> (nombre, rama, hash base, worktree, número, puertos, archivos y plan), según
> `C:\Users\Admin\claude-misiones\docs\PROCEDIMIENTO-MISIONES.md`.
> Borra las líneas de ayuda (las que empiezan con `>`) antes de entregarla.

**Fecha:** AAAA-MM-DD
**Nombre sugerido:** <nombre-en-minusculas-con-guiones> (opcional; rama `mision/<nombre>`)
**Specs relacionadas:** <número y nombre, p. ej. 050-agente-de-logistica> (opcional)

## 1. Qué quiero
> En lenguaje natural: qué debe pasar cuando la misión termine. Una o dos frases.

## 2. Por qué
> El problema o la necesidad que lo origina (un caso real, una queja, un error visto).

## 3. Alcance
**Incluye:**
- 

**No incluye:**
- 

**Partes del sistema:** ☐ backend ☐ Panel (frontend) ☐ app del repartidor ☐ bot / agente de WhatsApp ☐ gps-service ☐ specs ☐ otra: ___

## 4. Cómo sabré que quedó bien
> Criterios de aceptación que se puedan comprobar.
- [ ] 
- [ ] 

## 5. Decisiones ya tomadas
> Lo que no hay que volver a preguntar.
- 

## 6. Preguntas abiertas
> Lo que Claude debe preguntar antes de seguir (decisión funcional importante).
- 

## 7. Pruebas
- **Pruebas acotadas:** ☐ sí, las que Claude considere ☐ solo estas: ___
- **Suite completa (~28 min, sola):** ☐ no ☐ sí, autorizada
- **Validación del frontend** (type-check, build y pruebas unitarias): ☐ sí ☐ no aplica
- **Corridas con costo** (p. ej. `agente:evaluar`, Gemini): ☐ no ☐ sí, tope de gasto: ___

## 8. Autorizaciones de esta misión
> Por defecto todo está en "no". Cada operación reservada necesita su autorización expresa.
- **Servidores locales** (solo en los puertos de la misión): ☐ no ☐ sí
- **Consultores** (Arturo Backend, Roberto Frontend; solo lectura): ☐ los que Claude crea necesarios ☐ no
- **Subagentes o sesiones adicionales con costo:** ☐ no ☐ sí, tope: ___
- **Commit en `mision/<nombre>` al terminar:** ☐ no, primero reviso ☐ sí
- **Integración, push y despliegue:** se autorizan aparte, después del informe.

## 9. Prioridad y plazo
- **Prioridad:** ☐ alta ☐ normal ☐ baja
- **Fecha límite:** (opcional)

## 10. Informe final esperado
> Lo que Claude entrega al terminar (la sesión se detiene después).
- Salida de `estado-mision.sh`, con los archivos nuevos.
- Qué se hizo y qué archivos cambiaron.
- Pruebas corridas y resultados.
- Evidencias en `C:\Users\Admin\respaldo-claude-inDriver\misiones\<nombre>\`.
- Gasto, riesgos y pendientes.
- Si la base `feature/smart-driver` avanzó.
- Propuesta de mensaje de commit.
- Specs que hay que versionar o actualizar.

## Notas
- 
