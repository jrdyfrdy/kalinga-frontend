import { findUserByToken } from '../middleware/auth.js';
import { PATIENT_DATA_STAFF } from '../middleware/roleCheck.js';

let ioInstance = null;

const normalize = (value) => String(value ?? '').trim().toUpperCase();

/** The rooms for one report. Empty when neither a case nor a patient is named. */
export const pcrRooms = ({ caseNo, patientUuid } = {}) => {
  const rooms = [];
  if (normalize(caseNo)) rooms.push(`pcr:case:${normalize(caseNo)}`);
  if (normalize(patientUuid)) rooms.push(`pcr:patient:${normalize(patientUuid)}`);
  return rooms;
};

const requireMedicalStaff = async (socket, next) => {
  try {
    const token = socket.handshake.auth?.token;
    const user = typeof token === 'string' ? await findUserByToken(token) : null;
    next(PATIENT_DATA_STAFF.includes(user?.role) ? undefined : new Error('Unauthorized'));
  } catch {
    next(new Error('Unauthorized'));
  }
};

export const startRealtime = (io) => {
  ioInstance = io;

  io.use(requireMedicalStaff);
  io.on('connection', (socket) => {
    socket.on('pcr:subscribe', (report) => {
      socket.join(pcrRooms(report ?? {}));
    });
  });
};

export const getIo = () => ioInstance;
