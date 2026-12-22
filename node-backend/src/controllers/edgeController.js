import crypto from 'crypto';
import response from '../utils/response.js';
import { getIo, pcrRooms } from '../realtime/io.js';

const ingestPcrPayload = async (req, res, next) => {
  try {
    const edgeKey = req.headers['x-edge-key'];
    if (!process.env.EDGE_DEVICE_API_KEY || edgeKey !== process.env.EDGE_DEVICE_API_KEY) {
      return response.unauthorized(res, 'Unauthorized edge device.');
    }

    const { case_no, patient_uuid, reading } = req.body || {};

    if (!reading || typeof reading !== 'object') {
      return response.error(res, 'reading payload is required', 400);
    }

    const rooms = pcrRooms({ caseNo: case_no, patientUuid: patient_uuid });
    if (rooms.length === 0) {
      return response.error(res, 'case_no or patient_uuid is required', 400);
    }

    const payload = {
      eventId: crypto.randomUUID(),
      caseNo: case_no || null,
      patientUuid: patient_uuid || null,
      reading: {
        time: reading.time || new Date().toISOString().slice(11, 16),
        temperature: reading.temperature ?? null,
        spo2: reading.spo2 ?? reading.oxygen_saturation ?? null,
        pulse: reading.pulse ?? reading.heart_rate ?? null,
        rr: reading.rr ?? reading.respiratory_rate ?? null,
        bp: reading.bp ?? reading.blood_pressure ?? null,
      },
      sensor: reading.sensor || 'GY-906 MLX90614',
      ingestedAt: new Date().toISOString(),
      source: 'edge',
    };

    // Only the report this reading belongs to. Sending it wider puts it on other patients' reports.
    getIo()?.to(rooms).emit('pcr:edge-vitals', payload);

    return response.success(res, payload, 'PCR payload ingested from edge device.', 202);
  } catch (error) {
    next(error);
  }
};

export default { ingestPcrPayload };
