import { Router } from 'express';
import { authenticate, optionalAuth } from '../middleware/auth.js';
import { requireRole, STAFF } from '../middleware/roleCheck.js';
import dashboardController from '../controllers/dashboardController.js';

const router = Router();

// GET /api/dashboard/hospitals          — hospitals with dynamic occupancy calculation
router.get('/hospitals', optionalAuth, dashboardController.getDashboardHospitals);

// GET /api/dashboard/incidents/realtime — active (non-resolved) incidents for the live map/feed
router.get('/incidents/realtime', authenticate, requireRole(STAFF), dashboardController.getRealtimeIncidents);

export default router;
