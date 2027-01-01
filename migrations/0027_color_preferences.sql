CREATE TABLE color_preferences (
  user_id INTEGER PRIMARY KEY REFERENCES users(id),
  base TEXT NOT NULL CHECK (base IN ('navy','slate','blue','forest','warm')),
  park TEXT NOT NULL CHECK (park IN ('','navy','slate','blue','forest','warm')),
  facility TEXT NOT NULL CHECK (facility IN ('','navy','slate','blue','forest','warm')),
  version INTEGER NOT NULL CHECK (typeof(version)='integer' AND version>0)
);
