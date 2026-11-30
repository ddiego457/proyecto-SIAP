<?php

namespace EquipoSiap\Siap\model;

use EquipoSiap\Siap\config\Connect\ConnectDB;
use EquipoSiap\Siap\helpers\ValidationTrait;

class dependenciaModel extends ConnectDB
{
    use ValidationTrait;

    // Conexión interna
    private $conex;

    // === PROPIEDADES PRIVADAS DE LA ENTIDAD (Exigidas para seguridad/encapsulación) ===
    private $id;
    private $nombreDep;
    private $contrasena;
    private $rol;
    private $estado;

    public function __construct()
    {
        parent::__construct();
        $this->conex = $this->getConnection();
    }

    // ==========================================================
    // [R] - LEER: El controlador llama a getAll()
    // ==========================================================
    public function getAll()
    {
        return $this->executeSelectAll();
    }
    
    
    // Validación pública (API del modelo) que delega en el método privado.
    // Mantiene el encapsulamiento: el SQL real sigue siendo privado.
    public function existsByName(string $nombreDep, ?string $excludeId = null)
    {
        return $this->executeExistsByName($nombreDep, $excludeId);
    }

    // Método privado encargado del SQL de validación
    private function executeExistsByName(string $nombreDep, ?string $excludeId = null)
    {
        $query = "SELECT 1 FROM dependencias WHERE LOWER(TRIM(nom_dep)) = LOWER(TRIM(?))";
        $params = [$nombreDep];

        if ($excludeId !== null) {
            $query .= " AND id_dep <> ?";
            $params[] = $excludeId;
        }

        $stmt = $this->conex->prepare($query);
        $stmt->execute($params);
        return (bool) $stmt->fetchColumn();
    }

    // El método privado que de verdad ejecuta la consulta SQL
    private function executeSelectAll()
    {
        $stmt = $this->conex->prepare(
            "SELECT id_dep, nom_dep AS nombre_dep, estado
            FROM dependencias
            ORDER BY nom_dep ASC"
        );
        $stmt->execute();
        return $stmt->fetchAll();
    }

    // ==========================================================
    // [C] - CREAR: El controlador llama a add(...)
    // ==========================================================
    public function add(string $nombreDep)
    {
        $this->nombreDep = trim($nombreDep);
        if ($this->existsByName($this->nombreDep)) {
            return false;
        }
        return $this->executeInsert();
    }

    // El método privado que de verdad toca la Base de Datos
    private function executeInsert()
    {
        try {
            $query = "INSERT INTO dependencias (nom_dep, estado) VALUES (?, 1)";
            $stmt = $this->conex->prepare($query);
            $stmt->bindValue(1, $this->nombreDep);
            $stmt->execute();
            return true;
        } catch (\PDOException $e) {
            return false;
        }
    }

    // ==========================================================
    // [U] - ACTUALIZAR: El controlador llama a update(...)
    // ==========================================================
    public function update(string $id, string $nombreDep, ?int $nuevoEstado = null)
    {
        $this->id = $id;
        $this->nombreDep = trim($nombreDep);
        if ($this->existsByName($this->nombreDep, $this->id)) {
            return false;
        }
        $this->estado = $nuevoEstado;
        return $this->executeUpdate();
    }

    // El método privado que procesa la lógica dinámica de actualización SQL
    private function executeUpdate()
    {
        try {
            $query = "UPDATE dependencias SET nom_dep = ?";
            $params = [$this->nombreDep];

            if ($this->estado !== null) {
                $query .= ", estado = ?";
                $params[] = $this->estado;
            }

            $query .= " WHERE id_dep = ?";
            $params[] = $this->id;

            $stmt = $this->conex->prepare($query);
            $stmt->execute($params);
            return true;
        } catch (\PDOException $e) {
            return false;
        }
    }

    // ==========================================================
    // [D] - ELIMINAR: El controlador llama a delete(...)
    // ==========================================================

    // ¿Tiene ese responsable un cargo activo en esa dependencia? Lo usa el
    // controlador para bloquear la eliminación de la dependencia propia.
    public function esResponsableDeLaDependencia(string $idDep, int $idResponsable)
    {
        return $this->executeEsResponsableDeLaDependencia($idDep, $idResponsable);
    }

    private function executeEsResponsableDeLaDependencia(string $idDep, int $idResponsable)
    {
        if ($idResponsable <= 0) {
            return false;
        }
        $stmt = $this->conex->prepare(
            "SELECT 1 FROM cargo WHERE id_dep = ? AND id_responsable = ? AND estado = 1 LIMIT 1"
        );
        $stmt->bindValue(1, $idDep);
        $stmt->bindValue(2, $idResponsable, \PDO::PARAM_INT);
        $stmt->execute();
        return (bool) $stmt->fetchColumn();
    }

    public function delete(string $id)
    {
        // Guardamos el identificador de forma interna
        $this->id = $id;

        // Ejecutamos el borrado lógico en privado
        return $this->executeDelete();
    }

    // El método privado encargado del borrado lógico.
    // Además de desactivar la dependencia, da de baja a todos los
    // responsables que tengan un cargo activo en ella. Es la misma lógica
    // que responsableModel::executeDelete(), con la clave cambiada de
    // id_responsable a id_dep (como hace executeAssignToDependencia()).
    private function executeDelete()
    {
        $transaccion = false;
        try {
            // 1. Se capturan ANTES los responsables vinculados: si se hiciera
            //    después de cerrar los cargos, o con un IN sobre toda la tabla
            //    cargo, se darían de baja quienes solo estuvieron ahí antes.
            $stmt = $this->conex->prepare(
                "SELECT id_responsable FROM cargo WHERE id_dep = ? AND estado = 1"
            );
            $stmt->bindValue(1, $this->id);
            $stmt->execute();
            $ids = $stmt->fetchAll(\PDO::FETCH_COLUMN);

            $this->conex->beginTransaction();
            $transaccion = true;

            // 2. Desvincular: se cierra el cargo activo de la dependencia
            $stmt = $this->conex->prepare(
                "UPDATE cargo SET estado = 0, fecha_fin = ? WHERE id_dep = ? AND estado = 1"
            );
            $stmt->bindValue(1, date('Y-m-d'));
            $stmt->bindValue(2, $this->id);
            $stmt->execute();

            // 3. Dar de baja a TODOS los responsables vinculados
            if (!empty($ids)) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $stmt = $this->conex->prepare(
                    "UPDATE responsables SET estado = 0
                      WHERE estado = 1 AND id_responsable IN ($placeholders)"
                );
                $stmt->execute(array_map('intval', $ids));
            }

            // 4. La dependencia queda inactiva
            $stmt = $this->conex->prepare("UPDATE dependencias SET estado = 0 WHERE id_dep = ?");
            $stmt->bindValue(1, $this->id);
            $stmt->execute();

            $this->conex->commit();
            return true;
        } catch (\PDOException $e) {
            if ($transaccion) {
                $this->conex->rollBack();
            }
            return false;
        }
    }

    public function activate(string $id)
    {
    $this->id = $id;

        // Ejecutamos el borrado lógico en privado
        return $this->executeActivate($id);
        }

    // Activar una dependencia
    private function executeActivate()
    {
        try {
            $stmt = $this->conex->prepare("UPDATE dependencias SET estado = 1 WHERE id_dep = ?");
            $stmt->bindValue(1, $this->id);
            $stmt->execute();
            return true;
        } catch (\PDOException $e) {
            return false;
        }
    }
}
?>