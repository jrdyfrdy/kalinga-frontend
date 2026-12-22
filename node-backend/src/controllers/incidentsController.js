import incidentsService from '../services/incidentsService.js';
import response from '../utils/response.js';

const getAll = async (req, res, next) => {
  try {
    const result = await incidentsService.getAll(req.query);
    return response.paginated(res, result.data, result.pagination);
  } catch (err) { next(err); }
};

const getById = async (req, res, next) => {
  try {
    const data = await incidentsService.getById(req.params.id);
    if (!data) return response.notFound(res, 'Incident not found');
    return response.success(res, data);
  } catch (err) { next(err); }
};

export default { getAll, getById };
