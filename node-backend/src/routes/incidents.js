import { Router } from 'express';
import incidentsController from '../controllers/incidentsController.js';
import { authenticate } from '../middleware/auth.js';
import { requireRole, STAFF } from '../middleware/roleCheck.js';

// Read only. Incidents are created and changed through the Laravel API, which applies the dispatch rules.
const router = Router();

// GET    /api/incidents            — paginated + filterable, staff only
router.get('/', authenticate, requireRole(STAFF), incidentsController.getAll);

// GET    /api/incidents/:id        — staff only
router.get('/:id', authenticate, requireRole(STAFF), incidentsController.getById);

export default router;
