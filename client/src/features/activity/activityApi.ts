import { getRequest } from '../../api/api';
import type { ProcessingTask } from '../../types';

export async function loadProcessingTasks(limit = 20): Promise<ProcessingTask[]> {
  const tasks = await getRequest('/processing-tasks', { limit });
  return tasks || [];
}
