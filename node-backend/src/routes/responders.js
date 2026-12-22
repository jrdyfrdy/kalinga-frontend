import { Router } from 'express';
import respondersController from '../controllers/respondersController.js';
import { authenticate, optionalAuth } from '../middleware/auth.js';
import { requireRole, requireOwnerOrAdmin, STAFF } from '../middleware/roleCheck.js';

const router = Router();

// GET  /api/responders          — paginated list
router.get('/', authenticate, requireRole(STAFF), respondersController.getAll);

// GET  /api/responders/active   — only active/on-duty
router.get('/active', authenticate, requireRole(STAFF), respondersController.getActive);

// GET  /api/responders/stats    — on-duty / standby counts (for HealthRespondersCard)
router.get('/stats', optionalAuth, respondersController.getStats);

// GET  /api/responders/:id
router.get('/:id', authenticate, requireRole(STAFF), respondersController.getById);

// POST /api/responders          — admin only
router.post('/', authenticate, requireRole(['admin', 'doh_officer']), respondersController.create);

// PUT  /api/responders/:id/status — update duty status by user_id, own or admin
router.put(
  '/:id/status',
  authenticate,
  requireRole(['admin', 'doh_officer', 'responder']),
  requireOwnerOrAdmin,
  respondersController.updateStatus
);

// PUT  /api/responders/:id      — admin only
router.put('/:id', authenticate, requireRole(['admin', 'doh_officer']), respondersController.update);

export default router;
