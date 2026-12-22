export interface User { id: number; name: string; email: string; avatar_url: string | null }
export interface Quest {
  id: number; title: string; description: string; time_limit_seconds: number;
  task_count: number; rating: number | null; author: string; created_at: string;
}
export type AnswerType = 'choice' | 'text' | 'boolean' | 'image_point';
export type Point = { x: number; y: number };
export type Region = { x1: number; y1: number; x2: number; y2: number };
export type AnswerValue = string | boolean | Point;
export type Solution = { value: string | boolean } | Region;
export interface Task {
  id: number; position: number; title: string; question: string; answer_type: AnswerType;
  options: string[] | null; media_url: string | null; media_type: string | null;
  answer: AnswerValue | null; answered: boolean; is_correct?: boolean | null; solution?: Solution;
}
export interface Attempt {
  id: number; quest_id: number; started_at: string; expires_at: string; server_time: string;
  finished_at: string | null; score: number | null; rating: number | null; review: string | null; tasks: Task[];
}
export interface HistoryItem { id: number; quest_id: number; title: string; finished_at: string | null; score: number | null; rating: number | null }
export interface TaskDraft {
  key: string; title: string; question: string; answer_type: AnswerType;
  options: string[]; value: string | boolean; region: Region | null; media: File | null;
}
export interface Page<T> { data: T[]; current_page?: number; last_page?: number; meta?: { current_page: number; last_page: number } }
export interface Item<T> { data: T }
