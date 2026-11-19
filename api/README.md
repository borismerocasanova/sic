Consultas Validas

DELETE FROM usuarioperfilestablecimiento;
INSERT INTO usuarioperfilestablecimiento(usuarioid, perfilid, establecimientoid, fechacreacion, fechamodificacion, fechaeliminacion)
SELECT idusuario, perfilid, coalesce(establecimientoid, 0), fechacreacion, fechamodificacionclave, case when estado then now() else null end as fechaeliminacion FROM usuario;

update puntoemision set usuarioid = COALESCE((select idusuario from usuario where puntoemisionid = idpuntoemision LIMIT 1), 0);
